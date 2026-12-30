<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppNotification;
use App\Models\ChatMessage;
use App\Models\ChatThread;
use App\Models\User;
use App\Services\AppNotificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommunicationController extends Controller
{
    public function users(Request $request): JsonResponse
    {
        $user = $request->user();
        $query = User::query()
            ->where('id', '!=', $user->id)
            ->where('is_active', true)
            ->orderBy('name');

        if ($user->role !== 'admin') {
            $acceptedPeerIds = ChatThread::query()
                ->where('status', 'accepted')
                ->where(function ($threads) use ($user) {
                    $threads->where('requester_id', $user->id)
                        ->orWhere('recipient_id', $user->id);
                })
                ->get()
                ->map(fn (ChatThread $thread) => $thread->requester_id === $user->id
                    ? $thread->recipient_id
                    : $thread->requester_id);

            $query->where(function ($users) use ($acceptedPeerIds) {
                $users->where('role', 'admin');
                if ($acceptedPeerIds->isNotEmpty()) {
                    $users->orWhereKey($acceptedPeerIds);
                }
            });
        }

        return response()->json([
            'data' => $query->get(['id', 'name', 'email', 'role', 'phone'])
                ->map(fn (User $person) => [
                    'id' => $person->id,
                    'name' => $person->name,
                    'email' => $person->email,
                    'role' => $person->role,
                    'phone' => $person->phone,
                ]),
        ]);
    }

    public function threads(Request $request): JsonResponse
    {
        $user = $request->user();
        $threads = ChatThread::query()
            ->with(['requester:id,name,email,role', 'recipient:id,name,email,role'])
            ->where(function ($query) use ($user) {
                $query->where('requester_id', $user->id)
                    ->orWhere('recipient_id', $user->id);
            })
            ->withCount([
                'messages as unread_count' => fn ($query) => $query
                    ->whereNull('read_at')
                    ->where('sender_id', '!=', $user->id),
            ])
            ->with(['messages' => fn ($query) => $query->latest()->limit(1)])
            ->orderByRaw("CASE WHEN status = 'pending' THEN 0 ELSE 1 END")
            ->latest('updated_at')
            ->get()
            ->map(fn (ChatThread $thread) => $this->threadData($thread, $user));

        return response()->json(['data' => $threads]);
    }

    public function start(Request $request, AppNotificationService $notifications): JsonResponse
    {
        $data = $request->validate([
            'recipient_id' => ['required', 'integer', 'exists:users,id'],
        ]);
        $user = $request->user();
        $recipient = User::query()->whereKey($data['recipient_id'])->where('is_active', true)->firstOrFail();

        if ($recipient->id === $user->id) {
            throw ValidationException::withMessages(['recipient_id' => ['Choose another staff member.']]);
        }

        $existing = ChatThread::query()
            ->where(function ($query) use ($user, $recipient) {
                $query->where(function ($pair) use ($user, $recipient) {
                    $pair->where('requester_id', $user->id)->where('recipient_id', $recipient->id);
                })->orWhere(function ($pair) use ($user, $recipient) {
                    $pair->where('requester_id', $recipient->id)->where('recipient_id', $user->id);
                });
            })
            ->first();

        if ($existing) {
            if ($existing->status === 'blocked') {
                throw ValidationException::withMessages(['recipient_id' => ['This conversation is blocked.']]);
            }

            return response()->json(['data' => $this->threadData($existing->load('requester', 'recipient'), $user)]);
        }

        $isAdmin = $user->role === 'admin';
        $thread = ChatThread::create([
            'requester_id' => $user->id,
            'recipient_id' => $recipient->id,
            'status' => $isAdmin ? 'accepted' : 'pending',
            'accepted_at' => $isAdmin ? now() : null,
        ]);

        $notifications->notify(
            $recipient,
            'chat_request',
            $isAdmin ? 'New conversation' : 'Chat request',
            $isAdmin
                ? "{$user->name} started a conversation with you."
                : "{$user->name} wants to chat with you.",
            '/settings',
            ['thread_id' => $thread->id],
        );

        return response()->json(['data' => $this->threadData($thread->load('requester', 'recipient'), $user)], 201);
    }

    public function accept(Request $request, ChatThread $thread, AppNotificationService $notifications): JsonResponse
    {
        $user = $request->user();
        $this->assertParticipant($thread, $user);

        if ($thread->recipient_id !== $user->id) {
            throw ValidationException::withMessages(['thread' => ['Only the recipient can accept this chat request.']]);
        }

        $thread->update([
            'status' => 'accepted',
            'accepted_at' => now(),
            'blocked_at' => null,
        ]);
        $notifications->notify(
            $thread->requester,
            'chat_accepted',
            'Chat request accepted',
            "{$user->name} accepted your chat request.",
            '/settings',
            ['thread_id' => $thread->id],
        );

        return response()->json(['data' => $this->threadData($thread->load('requester', 'recipient'), $user)]);
    }

    public function block(Request $request, ChatThread $thread): JsonResponse
    {
        $user = $request->user();
        $this->assertParticipant($thread, $user);
        $thread->update([
            'status' => 'blocked',
            'blocked_at' => now(),
        ]);

        return response()->json(['data' => $this->threadData($thread->load('requester', 'recipient'), $user)]);
    }

    public function messages(Request $request, ChatThread $thread): JsonResponse
    {
        $user = $request->user();
        $this->assertParticipant($thread, $user);
        $this->assertCanSend($thread, $user);

        ChatMessage::query()
            ->where('thread_id', $thread->id)
            ->where('sender_id', '!=', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        $messages = $thread->messages()
            ->with('sender:id,name,email,role')
            ->oldest()
            ->get()
            ->map(fn (ChatMessage $message) => [
                'id' => $message->id,
                'sender_id' => $message->sender_id,
                'sender_name' => $message->sender->name,
                'body' => $message->body,
                'read_at' => $message->read_at,
                'created_at' => $message->created_at,
            ]);

        return response()->json(['data' => $messages]);
    }

    public function send(
        Request $request,
        ChatThread $thread,
        AppNotificationService $notifications,
    ): JsonResponse {
        $data = $request->validate([
            'body' => ['required', 'string', 'max:4000'],
        ]);
        $user = $request->user();
        $this->assertParticipant($thread, $user);
        $this->assertCanSend($thread, $user);

        $message = DB::transaction(function () use ($thread, $user, $data) {
            $message = ChatMessage::create([
                'thread_id' => $thread->id,
                'sender_id' => $user->id,
                'body' => trim($data['body']),
            ]);
            $thread->touch();

            return $message;
        });

        $recipientId = $thread->requester_id === $user->id
            ? $thread->recipient_id
            : $thread->requester_id;
        $notifications->notify(
            $recipientId,
            'chat_message',
            "Message from {$user->name}",
            mb_substr(trim($data['body']), 0, 140),
            '/settings',
            ['thread_id' => $thread->id],
        );

        return response()->json([
            'data' => [
                'id' => $message->id,
                'sender_id' => $message->sender_id,
                'sender_name' => $user->name,
                'body' => $message->body,
                'read_at' => null,
                'created_at' => $message->created_at,
            ],
        ], 201);
    }

    public function notifications(Request $request): JsonResponse
    {
        $notifications = AppNotification::query()
            ->where('user_id', $request->user()->id)
            ->latest()
            ->limit(50)
            ->get();

        return response()->json([
            'data' => [
                'notifications' => $notifications,
                'unread_count' => $notifications->whereNull('read_at')->count(),
            ],
        ]);
    }

    public function markNotificationRead(Request $request, AppNotification $notification): JsonResponse
    {
        if ($notification->user_id !== $request->user()->id) {
            abort(404);
        }

        $notification->update(['read_at' => now()]);

        return response()->json(['data' => $notification->refresh()]);
    }

    public function markAllNotificationsRead(Request $request): JsonResponse
    {
        AppNotification::query()
            ->where('user_id', $request->user()->id)
            ->whereNull('read_at')
            ->update(['read_at' => now()]);

        return response()->json(['data' => ['updated' => true]]);
    }

    private function threadData(ChatThread $thread, User $user): array
    {
        $peer = $thread->requester_id === $user->id
            ? $thread->recipient
            : $thread->requester;
        $latest = $thread->relationLoaded('messages')
            ? $thread->messages->sortByDesc('created_at')->first()
            : null;

        return [
            'id' => $thread->id,
            'status' => $thread->status,
            'peer' => [
                'id' => $peer->id,
                'name' => $peer->name,
                'email' => $peer->email,
                'role' => $peer->role,
            ],
            'latest_message' => $latest ? [
                'body' => $latest->body,
                'sender_id' => $latest->sender_id,
                'created_at' => $latest->created_at,
            ] : null,
            'unread_count' => $thread->unread_count ?? 0,
            'accepted_at' => $thread->accepted_at,
            'created_at' => $thread->created_at,
            'can_accept' => $thread->status === 'pending' && $thread->recipient_id === $user->id,
        ];
    }

    private function assertParticipant(ChatThread $thread, User $user): void
    {
        if ($thread->requester_id !== $user->id && $thread->recipient_id !== $user->id) {
            abort(404);
        }
    }

    private function assertCanSend(ChatThread $thread, User $user): void
    {
        if ($thread->status === 'blocked') {
            throw ValidationException::withMessages(['thread' => ['This conversation is blocked.']]);
        }

        if ($thread->status === 'accepted') {
            return;
        }

        $recipient = $thread->requester_id === $user->id
            ? $thread->recipient
            : $thread->requester;
        if ($user->role !== 'admin' && $recipient->role !== 'admin') {
            throw ValidationException::withMessages([
                'thread' => ['Wait for the recipient to accept this chat request.'],
            ]);
        }
    }
}
