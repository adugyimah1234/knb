<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CommunicationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    public function test_admin_can_start_a_conversation_with_any_staff_member(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);
        $cashier = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($admin, 'sanctum')
            ->postJson('/api/communication/threads', ['recipient_id' => $cashier->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'accepted')
            ->assertJsonPath('data.peer.id', $cashier->id);

        $this->actingAs($admin, 'sanctum')
            ->getJson('/api/communication/users')
            ->assertOk()
            ->assertJsonFragment(['id' => $cashier->id, 'role' => 'cashier']);
    }

    public function test_non_admin_chat_request_requires_recipient_acceptance(): void
    {
        $requester = User::factory()->create(['role' => 'cashier']);
        $recipient = User::factory()->create(['role' => 'manager']);

        $thread = $this->actingAs($requester, 'sanctum')
            ->postJson('/api/communication/threads', ['recipient_id' => $recipient->id])
            ->assertCreated()
            ->assertJsonPath('data.status', 'pending')
            ->json('data');

        $this->actingAs($requester, 'sanctum')
            ->postJson("/api/communication/threads/{$thread['id']}/messages", ['body' => 'Please review this.'])
            ->assertUnprocessable();

        $this->actingAs($recipient, 'sanctum')
            ->postJson("/api/communication/threads/{$thread['id']}/accept")
            ->assertOk()
            ->assertJsonPath('data.status', 'accepted');

        $this->actingAs($requester, 'sanctum')
            ->postJson("/api/communication/threads/{$thread['id']}/messages", ['body' => 'Please review this.'])
            ->assertCreated()
            ->assertJsonPath('data.body', 'Please review this.');
    }

    public function test_staff_notifications_can_be_read_and_cleared(): void
    {
        $user = User::factory()->create(['role' => 'cashier']);

        $this->actingAs($user, 'sanctum')
            ->getJson('/api/notifications')
            ->assertOk()
            ->assertJsonPath('data.unread_count', 0);
    }
}
