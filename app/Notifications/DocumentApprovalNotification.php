<?php

namespace App\Notifications;

use Illuminate\Notifications\Notification;

/**
 * In-app (database) notice about a document's approval: waiting for you, approved or rejected.
 */
class DocumentApprovalNotification extends Notification
{
    public const KIND_APPROVAL_REQUESTED = 'approval_requested';

    public const KIND_APPROVED = 'approved';

    public const KIND_REJECTED = 'rejected';

    public function __construct(
        public string $kind,
        public string $title,
        public string $message,
        public string $url,
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['database'];
    }

    /**
     * @return array{kind: string, title: string, message: string, url: string}
     */
    public function toArray(object $notifiable): array
    {
        return [
            'kind' => $this->kind,
            'title' => $this->title,
            'message' => $this->message,
            'url' => $this->url,
        ];
    }
}
