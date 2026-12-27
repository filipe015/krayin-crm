<?php

namespace Webkul\WhatsApp\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Webkul\Lead\Models\Pipeline;
use Webkul\Tag\Models\Tag;
use Webkul\WhatsApp\Channels\Waha\WahaClient;
use Webkul\WhatsApp\Models\Conversation;
use Webkul\WhatsApp\Models\Message;
use Webkul\WhatsApp\Models\Session;
use Webkul\WhatsApp\Support\AiAutoReply;
use Webkul\WhatsApp\Support\ConversationWindow;
use Webkul\WhatsApp\Support\InboxPresenter;
use Webkul\WhatsApp\Support\VoiceTranscoder;
use Webkul\WhatsApp\Support\WahaSessions;

class InboxController extends Controller
{
    private const LIST_SIZE = 30;

    private const THREAD_SIZE = 50;

    public function index(Request $request): View
    {
        // "?c=ID" opens the Inbox already on that conversation (used by the lead's WhatsApp button).
        $initial = $request->filled('c')
            ? Conversation::query()->visible()
                ->whereNotNull('session_id')
                ->with(['lead:id,title,lead_pipeline_stage_id', 'lead.stage:id,name', 'assignedUser:id,name', 'session:id,channel,status'])
                ->find((int) $request->query('c'))
            : null;

        return view('whatsapp::inbox.index', [
            'initial' => $initial ? $this->conversationData($initial) : null,
            'sessions' => WahaSessions::scope(Session::query())->when(bouncer()->getAllowedSessionIds(), fn ($query, $ids) => $query->whereIn('id', $ids))->orderBy('name')->get(['id', 'name']),
            'funnelFilters' => $this->funnelFilters(),
            'hub' => (bool) config('whatsapp.hub'),
            'cloudVoice' => VoiceTranscoder::available(),
            'urls' => [
                'conversations' => route('admin.whatsapp.inbox.conversations'),
                'messages' => route('admin.whatsapp.inbox.messages', ['id' => '__ID__']),
                'read' => route('admin.whatsapp.inbox.read', ['id' => '__ID__']),
                'claim' => route('admin.whatsapp.inbox.claim', ['id' => '__ID__']),
                'ai' => route('admin.whatsapp.inbox.ai', ['id' => '__ID__']),
                'status' => route('admin.whatsapp.inbox.status', ['id' => '__ID__']),
                'link' => route('admin.whatsapp.inbox.lead.link', ['id' => '__ID__']),
                'createLead' => route('admin.whatsapp.inbox.lead.create', ['id' => '__ID__']),
                'leadOptions' => route('admin.whatsapp.inbox.lead.options', ['id' => '__ID__']),
                'send' => route('admin.whatsapp.inbox.send', ['id' => '__ID__']),
                'typing' => config('whatsapp.send_typing') ? route('admin.whatsapp.inbox.typing', ['id' => '__ID__']) : null,
                'retry' => route('admin.whatsapp.inbox.retry', ['id' => '__ID__']),
                'schedule' => route('admin.whatsapp.inbox.schedule.update', ['id' => '__ID__']),
                'templates' => route('admin.whatsapp.inbox.templates.list', ['id' => '__ID__']),
                'sendTemplate' => route('admin.whatsapp.inbox.templates.send', ['id' => '__ID__']),
                'leadSearch' => route('admin.whatsapp.inbox.lead.search'),
                'quickReplies' => route('admin.whatsapp.quick-replies.list'),
                'funnel' => route('admin.whatsapp.inbox.funnel.show', ['id' => '__ID__']),
                'origin' => route('admin.whatsapp.inbox.origin', ['id' => '__ID__']),
                'funnelStage' => route('admin.whatsapp.inbox.funnel.stage', ['id' => '__ID__']),
                'funnelTags' => route('admin.whatsapp.inbox.funnel.tags.attach', ['id' => '__ID__']),
                'funnelTagOff' => route('admin.whatsapp.inbox.funnel.tags.detach', ['id' => '__ID__', 'tagId' => '__TAG__']),
            ],
        ]);
    }

    public function conversations(Request $request): JsonResponse
    {
        $filters = $request->validate([
            'tab' => ['nullable', 'in:queue,mine,all,closed'],
            'search' => ['nullable', 'string', 'max:100'],
            'unread' => ['nullable', 'boolean'],
            'session_id' => ['nullable', 'integer'],
            'stage_id' => ['nullable', 'string', 'regex:/^(none|\d+)$/'],
            'tag_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'sort' => ['nullable', 'in:recent,waiting'],
        ]);

        $userId = (int) auth()->guard('user')->id();

        // Inbound messages newer than what this user has already read in the conversation.
        $unread = fn ($query) => $query
            ->where('whatsapp_messages.direction', 'inbound')
            ->where('whatsapp_messages.id', '>', fn ($sub) => $sub
                ->from('whatsapp_conversation_reads as r')
                ->selectRaw('coalesce(max(r.last_read_message_id), 0)')
                ->whereColumn('r.conversation_id', 'whatsapp_messages.conversation_id')
                ->where('r.user_id', $userId));

        $query = Conversation::query()->visible()
            ->whereNotNull('session_id')
            ->with(['lead:id,title,lead_pipeline_stage_id', 'lead.stage:id,name', 'assignedUser:id,name', 'session:id,channel,status'])
            ->withCount([
                'messages as unread_count' => $unread,
                'messages as scheduled_count' => fn ($messages) => $messages->where('status', 'scheduled'),
            ]);

        match ($filters['tab'] ?? 'queue') {
            'queue' => $query->where('status', 'open')->whereNull('assigned_user_id'),
            'mine' => $query->where('status', 'open')->where('assigned_user_id', $userId),
            'all' => $query->where('status', 'open'),
            'closed' => $query->where('status', 'closed'),
        };

        if (filled($filters['search'] ?? null)) {
            $like = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
            $digits = preg_replace('/\D/', '', $filters['search']);

            $query->where(function ($search) use ($like, $digits) {
                $search->where('contact_name', 'like', $like)->orWhere('last_message_preview', 'like', $like);

                if ($digits !== '') {
                    $search->orWhere('contact_phone', 'like', '%'.$digits.'%');
                }
            });
        }

        if ($request->boolean('unread')) {
            $query->whereHas('messages', $unread);
        }

        if (! empty($filters['session_id'])) {
            $query->where('session_id', $filters['session_id']);
        }

        // "none" = conversations still without a lead; a number = leads at that pipeline stage.
        if (($filters['stage_id'] ?? null) === 'none') {
            $query->whereNull('lead_id');
        } elseif (! empty($filters['stage_id'])) {
            $query->whereHas('lead', fn ($lead) => $lead->where('lead_pipeline_stage_id', (int) $filters['stage_id']));
        }

        if (! empty($filters['tag_id'])) {
            $query->whereHas('lead.tags', fn ($tags) => $tags->where('tags.id', (int) $filters['tag_id']));
        }

        $offset = (((int) ($filters['page'] ?? 1)) - 1) * self::LIST_SIZE;

        // Conversations that need this user's eyes (unassigned or theirs), for the tab title.
        $unreadTotal = Conversation::query()->visible()
            ->whereNotNull('session_id')
            ->where('status', 'open')
            ->where(fn ($owner) => $owner->whereNull('assigned_user_id')->orWhere('assigned_user_id', $userId))
            ->whereHas('messages', $unread)
            ->count();

        // "waiting": the unread ones first, the oldest of them on top.
        $waiting = ($filters['sort'] ?? 'recent') === 'waiting';

        $rows = $query
            ->when($waiting, fn ($list) => $list->orderByRaw('case when unread_count > 0 then 0 else 1 end'))
            ->orderByRaw('coalesce(last_message_at, created_at) '.($waiting ? 'asc' : 'desc'))
            ->orderBy('id', $waiting ? 'asc' : 'desc')
            ->offset($offset)
            ->limit(self::LIST_SIZE + 1)
            ->get();

        return response()->json([
            'data' => $rows->take(self::LIST_SIZE)->map(fn (Conversation $conversation) => $this->conversationData($conversation))->values(),
            'has_more' => $rows->count() > self::LIST_SIZE,
            'unread_total' => $unreadTotal,
            'tab_counts' => config('whatsapp.hub') ? $this->tabCounts($userId) : null,
        ]);
    }

    /**
     * How many conversations each tab holds, whatever the filters in use.
     *
     * @return array{queue: int, mine: int, all: int, closed: int}
     */
    private function tabCounts(int $userId): array
    {
        $row = Conversation::query()->visible()
            ->whereNotNull('session_id')
            ->toBase()
            ->selectRaw("sum(status = 'open' and assigned_user_id is null) as queue")
            ->selectRaw("sum(status = 'open' and assigned_user_id = ?) as mine", [$userId])
            ->selectRaw("sum(status = 'open') as `all`")
            ->selectRaw("sum(status = 'closed') as closed")
            ->first();

        return array_map('intval', (array) $row);
    }

    public function messages(Request $request, int $id): JsonResponse
    {
        $conversation = $this->conversation($id);

        $query = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('status', '!=', 'scheduled')
            ->orderByDesc('id')
            ->limit(self::THREAD_SIZE + 1);

        if ($request->filled('before_id')) {
            $query->where('id', '<', (int) $request->query('before_id'));
        }

        $rows = $query->get();

        // Opening a thread is when WAHA is told to report this chat's typing state.
        if (! $request->filled('before_id')) {
            $this->subscribePresence($conversation);
        }

        return response()->json([
            'data' => $rows->take(self::THREAD_SIZE)->reverse()->values()->map(fn (Message $message) => InboxPresenter::message($message)),
            'has_more' => $rows->count() > self::THREAD_SIZE,
            'presence' => Cache::get('whatsapp.presence.'.$conversation->id),
            'scheduled' => Message::query()
                ->where('conversation_id', $conversation->id)
                ->where('status', 'scheduled')
                ->orderBy('scheduled_at')
                ->get()
                ->map(fn (Message $message) => InboxPresenter::message($message))
                ->values(),
        ]);
    }

    public function markRead(int $id): JsonResponse
    {
        $conversation = $this->conversation($id);

        $lastInboundId = Message::query()
            ->where('conversation_id', $conversation->id)
            ->where('direction', 'inbound')
            ->max('id');

        if ($lastInboundId) {
            DB::table('whatsapp_conversation_reads')->upsert([[
                'conversation_id' => $conversation->id,
                'user_id' => auth()->guard('user')->id(),
                'last_read_message_id' => $lastInboundId,
                'created_at' => now(),
                'updated_at' => now(),
            ]], ['conversation_id', 'user_id'], ['last_read_message_id', 'updated_at']);
        }

        return response()->json(['unread' => 0]);
    }

    public function claim(Request $request, int $id): JsonResponse
    {
        $conversation = $this->conversation($id);
        $user = auth()->guard('user')->user();

        $conversation->assigned_user_id = $request->boolean('release') ? null : $user->id;
        $conversation->save();

        return response()->json([
            'assigned' => $conversation->assigned_user_id ? ['id' => $user->id, 'name' => $user->name] : null,
        ]);
    }

    /**
     * Pauses or resumes the AI agent on this conversation.
     */
    public function ai(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['paused' => ['required', 'boolean']]);

        $conversation = $this->conversation($id);

        $data['paused'] ? AiAutoReply::pause($conversation, 'manual') : AiAutoReply::resume($conversation);

        return response()->json(['ai' => AiAutoReply::state($conversation->fresh())]);
    }

    public function status(Request $request, int $id): JsonResponse
    {
        $data = $request->validate(['status' => ['required', 'in:open,closed']]);

        $conversation = $this->conversation($id);
        $conversation->status = $data['status'];
        $conversation->save();

        return response()->json(['status' => $conversation->status]);
    }

    private function conversation(int $id): Conversation
    {
        return Conversation::query()->visible()->whereNotNull('session_id')->findOrFail($id);
    }

    private function conversationData(Conversation $conversation): array
    {
        return [
            'id' => $conversation->id,
            'session_id' => $conversation->session_id,
            'session_status' => $conversation->session?->status,
            'channel' => $conversation->session?->channel ?? 'waha',
            'window' => $conversation->session?->channel === 'cloud'
                ? [
                    'open' => ConversationWindow::isOpen($conversation->last_inbound_at),
                    'expires_at' => ConversationWindow::expiresAt($conversation)?->toIso8601String(),
                ]
                : null,
            'name' => $conversation->contact_name,
            'phone' => $conversation->contact_phone,
            'status' => $conversation->status,
            'preview' => $conversation->last_message_preview,
            'presence' => Cache::get('whatsapp.presence.'.$conversation->id),
            'unread' => (int) $conversation->unread_count,
            'scheduled' => (int) ($conversation->scheduled_count ?? 0),
            'sort_at' => ($conversation->last_message_at ?? $conversation->created_at)?->toIso8601String(),
            'lead' => $conversation->lead ? [
                'id' => $conversation->lead->id,
                'title' => $conversation->lead->title,
                'url' => route('admin.leads.view', $conversation->lead->id),
                'stage' => $conversation->lead->stage?->name,
            ] : null,
            // Click-to-WhatsApp ad that opened the chat ("Origem: anúncio" in the side panel).
            'ad' => $conversation->ad_captured_at !== null ? [
                'title' => $conversation->ad_title,
                'body' => $conversation->ad_body,
                'source_id' => $conversation->ad_source_id,
                // Only http(s) links are rendered as a link.
                'url' => preg_match('#^https?://#i', (string) $conversation->ad_source_url) ? $conversation->ad_source_url : null,
                'type' => $conversation->ad_source_type,
            ] : null,
            'ai' => AiAutoReply::state($conversation),
            'assigned' => $conversation->assignedUser
                ? ['id' => $conversation->assignedUser->id, 'name' => $conversation->assignedUser->name]
                : null,
        ];
    }

    /**
     * Stages and tags the list can be filtered by. The pipeline name is only added to a
     * stage when there is more than one pipeline, to tell apart stages named the same.
     *
     * @return array{stages: list<array{id: int, name: string}>, tags: list<array{id: int, name: string, color: ?string}>}
     */
    private function funnelFilters(): array
    {
        $pipelines = Pipeline::query()->with(['stages' => fn ($query) => $query->orderBy('sort_order')])->orderBy('id')->get();
        $several = $pipelines->count() > 1;

        $stages = $pipelines->flatMap(fn ($pipeline) => $pipeline->stages->map(fn ($stage) => [
            'id' => $stage->id,
            'name' => $several ? $pipeline->name.' · '.$stage->name : $stage->name,
        ]))->values();

        return [
            'stages' => $stages,
            'tags' => Tag::query()->orderBy('name')->limit(200)->get(['id', 'name', 'color']),
        ];
    }

    /**
     * Throttled to once every ten minutes per chat, and sent after the response so a slow
     * WAHA never delays opening a conversation. A failure only means no "typing" indicator.
     */
    private function subscribePresence(Conversation $conversation): void
    {
        $conversation->loadMissing('session:id,channel,external_id,status');

        if ($conversation->session?->channel !== 'waha' || $conversation->session?->status !== 'WORKING' || $conversation->chat_id === null) {
            return;
        }

        if (! Cache::add('whatsapp.presence-sub.'.$conversation->id, 1, 600)) {
            return;
        }

        $session = $conversation->session->external_id;
        $chatId = $conversation->chat_id;

        dispatch(function () use ($session, $chatId) {
            try {
                WahaClient::fromConfig()->subscribePresence($session, $chatId);
            } catch (\Throwable) {
                // Best effort.
            }
        })->afterResponse();
    }
}
