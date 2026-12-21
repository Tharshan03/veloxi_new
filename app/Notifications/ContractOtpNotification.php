<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\HtmlString;

/**
 * DEC-024 — Code de confirmation pour l'acceptation du contrat.
 *
 * Le code est genere et enregistre par le controleur : il est seulement
 * transmis ici, jamais regenere, afin que la preuve reste coherente.
 */
class ContractOtpNotification extends Notification
{
    use Queueable;

    public function __construct(
        protected string $code,
        protected string $contractVersion,
        protected int $validityMinutes = 10,
    ) {
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage())
            ->from(env('MAIL_FROM_ADDRESS'), env('APP_NAME'))
            ->subject(__('message.contract_otp_subject'))
            ->greeting(__('message.hello_name', ['name' => $notifiable->name]))
            ->line(__('message.contract_otp_intro', ['version' => $this->contractVersion]))
            ->line(new HtmlString('<b>' . $this->code . '<br></b>'))
            ->line(__('message.code_is_valid_for_minutes', ['minutes' => $this->validityMinutes]))
            ->line(__('message.contract_otp_ignore'))
            ->salutation(new HtmlString(__('message.regards') . '<br>' . env('APP_NAME')));
    }

    public function toArray($notifiable): array
    {
        return [];
    }
}
