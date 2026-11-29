<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * OpenAI tokens and spend per day per model, for the AI budget cap.
 */
class AiUsage extends Model
{
    protected $table = 'ai_usage';

    public $timestamps = false;

    protected $fillable = [
        'date',
        'model',
        'input_tokens',
        'output_tokens',
        'cost_usd',
    ];

    protected function casts(): array
    {
        return [
            'date' => 'date',
            'input_tokens' => 'integer',
            'output_tokens' => 'integer',
            'cost_usd' => 'decimal:6',
        ];
    }
}
