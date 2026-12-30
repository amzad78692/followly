<?php

namespace App\Enums;

/**
 * Why a user reported a profile or a collection. The app shows these as the choices of its
 * report sheet; `other` asks for details.
 */
enum ReportReason: string
{
    case Spam = 'spam';
    case Harassment = 'harassment';
    case Hate = 'hate';
    case Sexual = 'sexual';
    case Violence = 'violence';
    case Impersonation = 'impersonation';
    case Other = 'other';

    public function label(): string
    {
        return match ($this) {
            self::Spam => 'Spam or scam',
            self::Harassment => 'Harassment or bullying',
            self::Hate => 'Hate speech',
            self::Sexual => 'Sexual or explicit content',
            self::Violence => 'Violence or dangerous content',
            self::Impersonation => 'Impersonation',
            self::Other => 'Something else',
        };
    }

    /** @return array<string, string> value => label, for admin filters */
    public static function options(): array
    {
        return collect(self::cases())->mapWithKeys(fn (self $reason) => [$reason->value => $reason->label()])->all();
    }
}
