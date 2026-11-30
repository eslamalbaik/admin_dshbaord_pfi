<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Traits\ApiResponseTrait;
use App\Models\SupportTicket;
use App\Models\User;
use App\Notifications\SupportTicketContractorRepliedNotification;
use App\Notifications\SupportTicketCreatedNotification;
use App\Notifications\SupportTicketRepliedNotification;
use App\Notifications\SupportTicketStatusNotification;
use App\Services\AuditLogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

class SupportTicketController extends Controller
{
    use ApiResponseTrait;

    /** تنسيق تذكرة لاستجابة الـ API */
    private function format(SupportTicket $t): array
    {
        return [
            'id'             => $t->id,
            'contractor_id'  => $t->contractor_id,
            'contractor'     => $t->contractor?->name,
            'subject'        => $t->subject,
            'whatsapp_phone' => $t->whatsapp_phone,
            'category'       => $t->category,
            'category_label' => $t->category_label,
            'message'        => $t->message,
            'attachment_url' => $t->attachment_url,
            'status'         => $t->status,
            'status_label'   => $t->status_label,
            'reply'          => $t->reply,
            'replied_by'     => $t->repliedBy?->name,
            'replied_at'     => $t->replied_at,
            'created_at'     => $t->created_at,
            'messages'       => $this->formatMessages($t),
        ];
    }

    /** سجل المحادثة الكامل — الرسالة الأصلية أول فقاعة، ثم كل الردود بالترتيب الزمني */
    private function formatMessages(SupportTicket $t): array
    {
        return $t->messages->map(fn ($m) => [
            'id'             => $m->id,
            'sender_type'    => $m->sender_type,
            'sender_name'    => $m->sender_name,
            'message'        => $m->message,
            'attachment_url' => $m->attachment_url,
            'created_at'     => $m->created_at,
        ])->values()->all();
    }

    /**
     * تنسيق تفاصيل تذكرة — شكل أغنى من القائمة:
     * مرفق ككائن، الرد ككتلة متداخلة، وبيانات المقاول.
     */
    private function formatDetails(SupportTicket $t): array
    {
        return [
            'id'             => $t->id,
            'subject'        => $t->subject,
            'whatsapp_phone' => $t->whatsapp_phone,
            'category'       => $t->category,
            'category_label' => $t->category_label,
            'status'         => $t->status,
            'status_label'   => $t->status_label,
            'message'        => $t->message,
            'attachment'     => $t->attachment ? [
                'url'       => $t->attachment_url,
                'name'      => basename($t->attachment),
                'extension' => pathinfo($t->attachment, PATHINFO_EXTENSION),
            ] : null,
            'reply'          => $t->reply ? [
                'text'       => $t->reply,
                'replied_by' => $t->repliedBy?->name,
                'replied_at' => $t->replied_at,
            ] : null,
            'messages'       => $this->formatMessages($t),
            'contractor'     => $t->contractor ? [
                'id'                => $t->contractor->id,
                'name'              => $t->contractor->name,
                'membership_number' => $t->contractor->membership_number,
            ] : null,
            'created_at'     => $t->created_at,
            'updated_at'     => $t->updated_at,
        ];
    }

    // ═════════════════════════════════════════════════════════════════════════
    //  Contractor Mobile App — شاشة الدعم الفني والشكاوى
    // ═════════════════════════════════════════════════════════════════════════

    /**
     * POST /api/v1/contractor/support-tickets
     * يرسل المقاول طلب دعم/شكوى للإدارة.
     */
    public function store(Request $request)
    {
        $contractor = $request->user();

        $data = $request->validate([
            'subject'        => 'required|string|max:255',
            'whatsapp_phone' => 'required|string|max:20',
            'category'       => 'required|in:technical,complaint,inquiry,suggestion,other',
            'message'        => 'required|string|max:5000',
            'attachment'     => 'nullable|file|mimes:png,jpg,jpeg,webp,pdf|max:5120',
        ]);

        if ($request->hasFile('attachment')) {
            $data['attachment'] = $request->file('attachment')->store('support-attachments', 'public');
        }

        $ticket = SupportTicket::create([
            'contractor_id'   => $contractor->id,
            'subject'         => $data['subject'],
            'whatsapp_phone'  => $data['whatsapp_phone'],
            'category'        => $data['category'],
            'message'         => $data['message'],
            'attachment'      => $data['attachment'] ?? null,
            'status'          => 'open',
        ]);

        // إشعار الإدارة بوجود طلب دعم جديد
        $admins = User::dashboardRecipients('services.support_tickets');
        if ($admins->isNotEmpty()) {
            Notification::send($admins, new SupportTicketCreatedNotification($ticket));
        }

        $this->notifyContractor($ticket, 'received');

        return $this->success(
            $this->format($ticket),
            'تم إرسال طلبك بنجاح، وسيتم الرد عليك في أقرب وقت.',
            201,
        );
    }

    /**
     * GET /api/v1/contractor/support-tickets
     * قائمة تذاكر المقاول الحالي.
     */
    public function myTickets(Request $request)
    {
        $request->validate([
            'status' => 'nullable|in:' . implode(',', array_keys(SupportTicket::STATUS_LABELS)),
        ]);

        $paginator = SupportTicket::with(['repliedBy:id,name', 'messages'])
            ->where('contractor_id', $request->user()->id)
            ->when($request->filled('status'), fn ($q) => $q->where('status', $request->status))
            ->latest()
            ->paginate($request->integer('per_page', 15))
            ->through(fn ($t) => $this->format($t));

        return $this->paginated($paginator);
    }

    /**
     * GET /api/v1/contractor/support-tickets/{ticket}
     * تفاصيل تذكرة للمقاول (تذاكره فقط).
     */
    public function showMine(Request $request, SupportTicket $ticket)
    {
        if ($ticket->contractor_id !== $request->user()->id) {
            return $this->error('غير مصرّح بالوصول إلى هذا الطلب.', 403);
        }

        return $this->success($this->formatDetails(
            $ticket->load(['repliedBy:id,name', 'contractor:id,name,membership_number', 'messages'])
        ));
    }

    // ═════════════════════════════════════════════════════════════════════════
    //  Admin Dashboard
    // ═════════════════════════════════════════════════════════════════════════

    /** GET /api/v1/dashboard/support-tickets */
    public function index(Request $request)
    {
        $query = SupportTicket::with(['contractor:id,name', 'repliedBy:id,name', 'messages']);

        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        if ($request->filled('category')) {
            $query->where('category', $request->category);
        }

        if ($request->filled('search')) {
            $q = $request->search;
            $query->where(fn ($qb) =>
                $qb->where('subject', 'like', "%{$q}%")
                   ->orWhereHas('contractor', fn ($c) => $c->where('name', 'like', "%{$q}%"))
            );
        }

        $paginator = $query->latest()->paginate(15)->through(fn ($t) => $this->format($t));

        return $this->paginated($paginator);
    }

    /**
     * GET /api/v1/dashboard/support-tickets/{ticket}
     *
     * نفس شكل صف القائمة (format) لأن نافذة التذكرة باللوحة مبنية عليه: اسم المقاول نص
     * و attachment_url مباشر. formatDetails (شكل التطبيق) بيرجّع contractor ككائن، فلما
     * تنفتح التذكرة من إشعار كان اسم المقاول يطلع JSON خام والمرفق يختفي.
     */
    public function show(SupportTicket $ticket)
    {
        $data = $this->format(
            $ticket->load(['contractor:id,name,membership_number', 'repliedBy:id,name', 'messages'])
        );
        $data['membership_number'] = $ticket->contractor?->membership_number;

        return $this->success($data);
    }

    /**
     * POST /api/v1/dashboard/support-tickets/{ticket}/reply
     * ترد الإدارة على التذكرة (رسالة جديدة بالمحادثة) → إشعار للمقاول عبر البريد والتطبيق.
     */
    public function reply(Request $request, SupportTicket $ticket)
    {
        $data = $request->validate([
            'reply' => 'required|string|max:5000',
        ]);

        $ticket->messages()->create([
            'sender_type' => 'admin',
            'sender_id'   => Auth::id(),
            'message'     => $data['reply'],
        ]);

        // نحافظ على reply/replied_by/replied_at كـ"آخر رد" لعرضه بقائمة التذاكر بدون تحميل المحادثة كاملة
        $ticket->update([
            'reply'      => $data['reply'],
            'status'     => $ticket->status === 'closed' ? 'closed' : 'answered',
            'replied_by' => Auth::id(),
            'replied_at' => now(),
        ]);

        // إشعار المقاول (push + قائمة إشعاراته) — فشله ما يفشّل الرد، لأن الرد انحفظ قبل هالسطر.
        try {
            $ticket->contractor?->notify(new SupportTicketRepliedNotification($ticket, $data['reply'], Auth::user()?->name));
        }
        catch (\Throwable $e) {
            Log::warning('Failed to send support ticket reply notification', [
                'ticket_id' => $ticket->id,
                'error'     => $e->getMessage(),
            ]);
        }

        AuditLogService::record(Auth::user(), 'support_ticket.replied', $ticket);

        return $this->success(
            $this->format($ticket->fresh(['contractor:id,name', 'repliedBy:id,name', 'messages'])),
            'تم إرسال الرد بنجاح.',
        );
    }

    /**
     * POST /api/v1/contractor/support-tickets/{ticket}/reply
     * يضيف المقاول رسالة متابعة على تذكرته — يعيد فتحها تلقائياً إن كانت "تم الرد".
     */
    public function replyMine(Request $request, SupportTicket $ticket)
    {
        $contractor = $request->user();

        if ($ticket->contractor_id !== $contractor->id) {
            return $this->error('غير مصرّح بالوصول إلى هذا الطلب.', 403);
        }

        if ($ticket->status === 'closed') {
            return $this->error('هذا الطلب مغلق ولا يمكن إضافة رسائل جديدة عليه.', 422);
        }

        $data = $request->validate([
            'message' => 'required|string|max:5000',
        ]);

        $ticket->messages()->create([
            'sender_type' => 'contractor',
            'sender_id'   => $contractor->id,
            'message'     => $data['message'],
        ]);

        if ($ticket->status === 'answered') {
            $ticket->update(['status' => 'open']);
        }

        $admins = User::dashboardRecipients('services.support_tickets');
        if ($admins->isNotEmpty()) {
            try {
                Notification::send($admins, new SupportTicketContractorRepliedNotification($ticket));
            }
            catch (\Throwable $e) {
                Log::warning('Failed to send contractor-follow-up notification', [
                    'ticket_id' => $ticket->id,
                    'error'     => $e->getMessage(),
                ]);
            }
        }

        return $this->success(
            $this->formatDetails($ticket->fresh(['repliedBy:id,name', 'contractor:id,name,membership_number', 'messages'])),
            'تم إرسال رسالتك بنجاح.',
        );
    }

    /** إشعار المقاول بحالة تذكرته؛ فشله ما يوقف الطلب. */
    private function notifyContractor(SupportTicket $ticket, string $event): void
    {
        try {
            $ticket->contractor?->notify(new SupportTicketStatusNotification($ticket, $event));
        }
        catch (\Throwable $e) {
            Log::warning('Failed to send support-ticket status notification', [
                'ticket_id' => $ticket->id,
                'event'     => $event,
                'error'     => $e->getMessage(),
            ]);
        }
    }

    /** PATCH /api/v1/dashboard/support-tickets/{ticket}/status */
    public function updateStatus(Request $request, SupportTicket $ticket)
    {
        $data = $request->validate([
            'status' => 'required|in:open,in_progress,answered,closed',
        ]);

        $oldStatus = $ticket->getOriginal('status');

        $ticket->update(['status' => $data['status']]);

        // "تم الرد" بدون إشعار (قرار الإدارة)، و"مفتوحة" إعادة فتح داخلية
        if ($oldStatus !== $data['status'] && in_array($data['status'], ['in_progress', 'closed'], true)) {
            $this->notifyContractor($ticket, $data['status']);
        }

        AuditLogService::record(Auth::user(), 'support_ticket.status_changed', $ticket, ['old_status' => $oldStatus, 'new_status' => $data['status']]);

        return $this->success($this->format($ticket), 'تم تحديث حالة الطلب.');
    }

    /** DELETE /api/v1/dashboard/support-tickets/{ticket} */
    public function destroy(SupportTicket $ticket)
    {
        AuditLogService::record(Auth::user(), 'support_ticket.deleted', $ticket);

        $ticket->delete();

        return $this->success(message: 'تم حذف الطلب.');
    }
}
