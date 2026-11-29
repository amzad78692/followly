<?php

namespace App\Settings;

use Spatie\LaravelSettings\Settings;

/**
 * Admin switch that stops every OpenAI call (Settings → AI in the admin).
 */
class AiSettings extends Settings
{
    public bool $paused;

    public static function group(): string
    {
        return 'ai';
    }
}
