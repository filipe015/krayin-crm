<?php

namespace Webkul\WhatsApp\Http\Controllers;

use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Webkul\WhatsApp\Models\OptOut;
use Webkul\WhatsApp\Support\Campaigns\CampaignPhone;
use Webkul\WhatsApp\Support\Campaigns\CampaignSchema;
use Webkul\WhatsApp\Support\Campaigns\OptOuts;

/**
 * WhatsApp → Campanhas → Opt-out: the people who do not receive campaigns or automatic follow-ups.
 */
class OptOutController extends Controller
{
    public function index(): View
    {
        if (! CampaignSchema::ready()) {
            return view('whatsapp::campaigns.missing');
        }

        return view('whatsapp::campaigns.optouts', [
            'urls' => [
                'list' => route('admin.whatsapp.campaigns.optouts.list'),
                'store' => route('admin.whatsapp.campaigns.optouts.store'),
                'delete' => route('admin.whatsapp.campaigns.optouts.delete', ['id' => '__ID__']),
                'campaigns' => route('admin.whatsapp.campaigns.index'),
            ],
        ]);
    }

    public function list(Request $request): JsonResponse
    {
        $this->ensureReady();

        $digits = preg_replace('/\D/', '', (string) $request->query('search', ''));

        $page = OptOut::query()
            ->leftJoin('whatsapp_campaigns as c', 'c.id', '=', 'whatsapp_optouts.campaign_id')
            ->leftJoin('users as u', 'u.id', '=', 'whatsapp_optouts.created_by')
            ->when($digits !== '', fn ($query) => $query->where('whatsapp_optouts.phone', 'like', '%'.$digits.'%'))
            ->orderByDesc('whatsapp_optouts.id')
            ->select('whatsapp_optouts.*', 'c.name as campaign_name', 'u.name as user_name')
            ->paginate(50);

        return response()->json([
            'data' => collect($page->items())->map(fn ($row) => [
                'id' => $row->id,
                'phone' => $row->phone,
                'source' => trans('whatsapp::app.campaigns.optouts.sources.'.$row->source),
                'campaign' => $row->campaign_name,
                'user' => $row->user_name,
                'created_at' => $row->created_at?->setTimezone(config('app.timezone'))->format('d/m/Y H:i'),
            ])->values(),
            'meta' => ['page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'total' => $page->total()],
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->ensureReady();

        $phone = $request->validate(['phone' => ['required', 'string', 'max:40']])['phone'];

        abort_if(CampaignPhone::canonical($phone) === null, 422, trans('whatsapp::app.campaigns.optouts.invalid_phone'));

        $optOut = OptOuts::add($phone, 'manual', null, auth()->guard('user')->id());

        return response()->json(['data' => ['id' => $optOut?->id, 'phone' => $optOut?->phone]], 201);
    }

    public function destroy(int $id): JsonResponse
    {
        $this->ensureReady();

        OptOut::query()->findOrFail($id)->delete();

        return response()->json(['deleted' => true]);
    }

    private function ensureReady(): void
    {
        abort_unless(CampaignSchema::ready(), 503, trans('whatsapp::app.campaigns.missing_tables'));
    }
}
