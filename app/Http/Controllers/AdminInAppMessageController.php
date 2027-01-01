<?php

namespace App\Http\Controllers;

use App\Models\InAppMessage;
use App\Models\InAppMessageDismissal;
use App\Models\InAppMessageEvent;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AdminInAppMessageController extends Controller
{
    public function index(): JsonResponse
    {
        $messages = InAppMessage::query()
            ->orderByDesc('priority')
            ->orderByDesc('id')
            ->get();

        $statsByMessage = InAppMessageEvent::query()
            ->selectRaw('in_app_message_id, event, COUNT(*) as c')
            ->whereIn('in_app_message_id', $messages->pluck('id'))
            ->groupBy('in_app_message_id', 'event')
            ->get()
            ->groupBy('in_app_message_id');

        $items = $messages->map(function (InAppMessage $m) use ($statsByMessage) {
            $rows = $statsByMessage->get($m->id, collect());
            $byEvent = $rows->pluck('c', 'event');

            return $m->toAdminArray([
                'sent' => (int) ($byEvent[InAppMessageEvent::EVENT_DELIVERED] ?? 0),
                'viewed' => (int) ($byEvent[InAppMessageEvent::EVENT_VIEWED] ?? 0),
                'cta' => (int) ($byEvent[InAppMessageEvent::EVENT_CTA] ?? 0),
                'closed' => (int) ($byEvent[InAppMessageEvent::EVENT_CLOSED] ?? 0),
            ]);
        })->values();

        return response()->json(['data' => $items]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $this->validated($request);
        $data = $this->applyAudienceTarget($request, $data);
        $message = InAppMessage::create($data);

        return response()->json([
            'success' => true,
            'item' => $message->toAdminArray(),
        ], 201);
    }

    public function update(Request $request, InAppMessage $inAppMessage): JsonResponse
    {
        $data = $this->validated($request, partial: true);
        $data = $this->applyAudienceTarget($request, $data, $inAppMessage);

        $inAppMessage->fill($data);
        $inAppMessage->save();

        // После правки тестового сообщения — снова показать админу (сброс dismiss + события актёра).
        if ($inAppMessage->audience === InAppMessage::AUDIENCE_SELF && $inAppMessage->target_user_id) {
            InAppMessageDismissal::query()
                ->where('in_app_message_id', $inAppMessage->id)
                ->where('user_id', $inAppMessage->target_user_id)
                ->delete();

            InAppMessageEvent::query()
                ->where('in_app_message_id', $inAppMessage->id)
                ->where('actor_key', 'u:'.$inAppMessage->target_user_id)
                ->delete();
        }

        return response()->json([
            'success' => true,
            'item' => $inAppMessage->fresh()->toAdminArray(),
        ]);
    }

    public function destroy(InAppMessage $inAppMessage): JsonResponse
    {
        $inAppMessage->delete();

        return response()->json([
            'success' => true,
            'message' => 'Сообщение удалено',
        ]);
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    private function applyAudienceTarget(Request $request, array $data, ?InAppMessage $existing = null): array
    {
        $audience = $data['audience'] ?? $existing?->audience ?? InAppMessage::AUDIENCE_ALL;

        if ($audience === InAppMessage::AUDIENCE_SELF) {
            $data['audience'] = InAppMessage::AUDIENCE_SELF;
            $data['target_user_id'] = (int) $request->user()->id;
        } elseif (array_key_exists('audience', $data)) {
            $data['target_user_id'] = null;
        }

        return $data;
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, bool $partial = false): array
    {
        $required = $partial ? 'sometimes' : 'required';

        $data = $request->validate([
            'title' => [$required, 'string', 'max:255'],
            'body' => [$required, 'string', 'max:5000'],
            'image_url' => ['nullable', 'string', 'max:2048'],
            'cta_label' => ['nullable', 'string', 'max:100'],
            'cta_url' => ['nullable', 'string', 'max:2048'],
            'audience' => [$required, Rule::in(InAppMessage::AUDIENCES)],
            'is_active' => ['nullable', 'boolean'],
            'active_from' => ['nullable', 'date'],
            'active_until' => ['nullable', 'date', 'after_or_equal:active_from'],
            'priority' => ['nullable', 'integer', 'min:0', 'max:10000'],
        ]);

        if (! $partial) {
            $data['is_active'] = $data['is_active'] ?? true;
            $data['priority'] = $data['priority'] ?? 0;
            $data['audience'] = $data['audience'] ?? InAppMessage::AUDIENCE_ALL;
        }

        if (array_key_exists('cta_label', $data) && $data['cta_label'] === '') {
            $data['cta_label'] = null;
        }
        if (array_key_exists('cta_url', $data) && $data['cta_url'] === '') {
            $data['cta_url'] = null;
        }
        if (array_key_exists('image_url', $data) && $data['image_url'] === '') {
            $data['image_url'] = null;
        }

        return $data;
    }
}
