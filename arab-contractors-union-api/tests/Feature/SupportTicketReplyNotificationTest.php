<?php

namespace Tests\Feature;

use App\Models\Contractor;
use App\Models\SupportTicket;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * رد الإدارة على تذكرة دعم لازم يوصل المقاول كإشعار ويظهر بقائمة إشعاراته
 * (GET contractor/notifications)، مع اسم الموظف اللي ردّ.
 */
class SupportTicketReplyNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_reply_lands_in_contractor_notification_list_with_replier_name(): void
    {
        $contractor = Contractor::create([
            'name'              => 'شركة الرد',
            'membership_number' => '964_g',
            'phone'             => '0590012345',
            'password'          => Hash::make('Test@1234'),
            'status'            => 'active',
            'is_frozen'         => false,
            'phone_verified_at' => now(),
        ]);
        $ticket = SupportTicket::create([
            'contractor_id' => $contractor->id,
            'subject'       => 'مشكلة بالدخول',
            'category'      => 'technical',
            'message'       => 'نص',
            'status'        => 'open',
        ]);
        $admin = User::factory()->create(['role' => 'admin', 'name' => 'سامي الدعم']);

        Sanctum::actingAs($admin, ['*']);
        $this->postJson("/api/v1/dashboard/support-tickets/{$ticket->id}/reply", ['reply' => 'تم حل المشكلة'])
            ->assertOk()
            ->assertJsonPath('items.replied_by', 'سامي الدعم');

        Sanctum::actingAs($contractor, ['*']);
        app('auth')->guard('contractor')->setUser($contractor);

        $list = $this->getJson('/api/v1/contractor/auth/notifications')
            ->assertOk()
            ->assertJsonPath('items.unread_count', 1)
            ->json('items.notifications.data');
        $replied = collect($list)->first(fn ($n) => ($n['data']['type'] ?? null) === 'support_ticket_replied');

        $this->assertNotNull($replied, 'رد الإدارة لم يظهر بقائمة إشعارات المقاول');
        $data = $replied['data'];
        $this->assertSame($ticket->id, $data['ticket_id']);
        $this->assertSame('سامي الدعم', $data['replied_by']);
        $this->assertStringContainsString('سامي الدعم', $data['message']);
    }
}
