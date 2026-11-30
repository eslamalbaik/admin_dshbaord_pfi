<?php

namespace App\Notifications;

use App\Models\SupportTicket;
use App\Notifications\Channels\FcmChannel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;

/**
 * إشعار للمقاول عند رد الإدارة على تذكرته — push على الجوال + سطر بقائمة إشعاراته
 * (contractor/notifications). اسم الموظف اللي ردّ بيطلع بنص الإشعار.
 */
class SupportTicketRepliedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(protected SupportTicket $ticket, protected string $reply, protected ?string $repliedBy = null)
    {
    }

    public function via(object $notifiable): array
    {
        return ['database', FcmChannel::class];
    }

    public function toArray(object $notifiable): array
    {
        $subject = $this->ticket->subject;
        $message = $this->repliedBy
            ? "ردّ {$this->repliedBy} من فريق الدعم الفني على طلبك «{$subject}»."
            : "تم الرد على طلبك «{$subject}» من فريق الدعم الفني.";

        return [
            'type'       => 'support_ticket_replied',
            'ticket_id'  => $this->ticket->id,
            'status'     => $this->ticket->status,
            'subject'    => $subject,
            'reply'      => $this->reply,
            'replied_by' => $this->repliedBy,
            'title'      => 'تم الرد على طلب الدعم',
            'message'    => $message,
        ];
    }
}
