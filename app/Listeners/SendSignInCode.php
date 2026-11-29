<?php

namespace App\Listeners;

use App\Services\NotificationService;
use Whilesmart\UserAuthentication\Events\VerificationCodeGeneratedEvent;

class SendSignInCode
{
    public function __construct(private NotificationService $notificationService)
    {
    }

    public function handle(VerificationCodeGeneratedEvent $event): void
    {
        if ($event->purpose !== 'contact_login' || $event->type !== 'email') {
            return;
        }

        $this->notificationService->sendEmailNotification([
            'to' => $event->contact,
            'subject' => __('Your Trakli sign-in code'),
            'body' => __('Your Trakli sign-in code is :code. It expires in :minutes minutes. If you did not ask for it, you can ignore this email.', [
                'code' => $event->code,
                'minutes' => config('user-authentication.email_login.code_expiry_minutes'),
            ]),
        ]);
    }
}
