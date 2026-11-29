<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Illuminate\Support\Number;

class AiBudgetReached extends Notification
{
    use Queueable;

    public function __construct(public float $spent, public float $limit) {}

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('AI budget reached: post tagging and briefings are paused')
            ->line('OpenAI spending this month is '.Number::currency($this->spent).' of the '.Number::currency($this->limit).' budget.')
            ->line('New posts will not get topics or summaries, and no AI briefings are written, until next month.')
            ->line('To resume now, raise OPENAI_MONTHLY_BUDGET_USD in .env.');
    }
}
