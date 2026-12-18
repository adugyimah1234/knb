<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\NotificationTemplate;
use App\Models\OutboundNotification;
use App\Services\CustomerNotificationService;
use App\Services\HubtelSmsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class AdminNotificationController extends Controller
{
    public function templates(): JsonResponse
    {
        return response()->json(['data' => NotificationTemplate::query()->orderBy('code')->get()]);
    }

    public function storeTemplate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'code' => [
                'required',
                'string',
                'max:64',
                Rule::in(CustomerNotificationService::TEMPLATE_CODES),
                Rule::unique('notification_templates', 'code')->where('channel', $request->input('channel')),
            ],
            'name' => ['required', 'string', 'max:255'],
            'channel' => ['required', Rule::in(['sms', 'email'])],
            'subject' => ['required_if:channel,email', 'nullable', 'string', 'max:255'],
            'body' => ['required', 'string', 'max:'.($request->input('channel') === 'sms' ? 1600 : 100000)],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        $data['variables'] = $this->templateVariables($data['body'], $data['subject'] ?? '');
        $template = NotificationTemplate::create($data);

        return response()->json(['data' => $template], 201);
    }

    public function updateTemplate(Request $request, NotificationTemplate $template): JsonResponse
    {
        $data = $request->validate([
            'name' => ['sometimes', 'required', 'string', 'max:255'],
            'subject' => ['sometimes', 'required', 'string', 'max:255'],
            'body' => ['sometimes', 'required', 'string', 'max:'.($template->channel === 'sms' ? 1600 : 100000)],
            'is_active' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('body', $data) || array_key_exists('subject', $data)) {
            $data['variables'] = $this->templateVariables(
                $data['body'] ?? $template->body,
                $data['subject'] ?? $template->subject ?? '',
            );
        }

        $template->update($data);

        return response()->json(['data' => $template->refresh()]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['queued', 'sending', 'sent', 'failed'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $notifications = OutboundNotification::query()
            ->with('providerIntegration:id,code,name')
            ->when(isset($data['status']), fn ($query) => $query->where('status', $data['status']))
            ->latest()
            ->paginate(min($request->integer('per_page', 25), 100));

        return response()->json(['data' => $notifications]);
    }

    public function retry(OutboundNotification $notification, CustomerNotificationService $notificationService): JsonResponse
    {
        return response()->json([
            'data' => $notificationService->retry($notification),
        ], 202);
    }

    public function refreshSmsStatus(
        OutboundNotification $notification,
        HubtelSmsService $smsService,
    ): JsonResponse {
        return response()->json([
            'data' => $smsService->refreshDeliveryStatus($notification),
        ]);
    }

    private function templateVariables(string ...$texts): array
    {
        $usedVariables = [];
        foreach ($texts as $text) {
            preg_match_all('/\{([a-z_]+)\}/', $text, $matches);
            $usedVariables = [...$usedVariables, ...$matches[1]];
        }

        $unknown = array_diff($usedVariables, CustomerNotificationService::TEMPLATE_VARIABLES);
        if ($unknown !== []) {
            throw ValidationException::withMessages([
                'body' => ['Unsupported placeholders: '.implode(', ', $unknown).'.'],
            ]);
        }

        return array_values(array_unique($usedVariables));
    }
}
