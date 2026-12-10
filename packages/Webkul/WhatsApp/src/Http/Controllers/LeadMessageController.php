<?php

namespace Webkul\WhatsApp\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Routing\Controller;
use Webkul\Lead\Repositories\LeadRepository;
use Webkul\WhatsApp\Models\Message;

class LeadMessageController extends Controller
{
    public function __construct(protected LeadRepository $leadRepository) {}

    public function index(int $leadId): JsonResponse
    {
        $lead = $this->leadRepository->findOrFail($leadId);

        $userIds = bouncer()->getAuthorizedUserIds();

        if ($userIds !== null && ! in_array($lead->user_id, $userIds)) {
            abort(404);
        }

        $messages = Message::query()
            ->whereHas('conversation', fn ($query) => $query->where('lead_id', $leadId)
                ->when(bouncer()->getAllowedSessionIds() !== null, fn ($inner) => $inner->whereIn('session_id', bouncer()->getAllowedSessionIds() ?: [0])))
            ->with('conversation:id,canal_origem')
            ->oldest('created_at')
            ->oldest('id')
            ->get()
            ->map(fn (Message $message) => [
                'id'             => $message->id,
                'direction'      => $message->direction,
                'sender_name'    => $message->sender_name,
                'content'        => $message->content,
                'message_type'   => $message->message_type,
                'canal_origem'   => $message->conversation->canal_origem,
                'occurred_at'    => $message->created_at?->toISOString(),
            ]);

        return response()->json([
            'data' => $messages,
        ]);
    }
}
