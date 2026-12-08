<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

/**
 * system_settings 🌐 — platform-level setting (tenant से जुड़ी नहीं)। पढ़ने/लिखने के लिए
 * सीधे इस model की जगह App\Support\SystemSettings इस्तेमाल करें (defaults + cache)।
 */
#[Fillable(['key', 'value', 'updated_by'])]
class SystemSetting extends Model
{
    protected function casts(): array
    {
        return [
            'value' => 'json',
        ];
    }
}
