<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Concerns\HasUlids;
use Illuminate\Database\Eloquent\Model;

/**
 * Model में दो IDs:
 * - `id`   (BIGINT, अंदरूनी joins के लिए — primary key ही रहता है)
 * - `ulid` (CHAR 26, URL/API में दिखने वाली public ID — अपने-आप बनती है)
 *
 * Route model binding भी `ulid` से होगी: /api/v1/contacts/01JF8X…
 *
 * @mixin Model
 */
trait HasPublicUlid
{
    use HasUlids;

    /** सिर्फ़ `ulid` column में ULID भरो; `id` auto-increment ही रहे। */
    public function uniqueIds(): array
    {
        return ['ulid'];
    }

    public function getRouteKeyName(): string
    {
        return 'ulid';
    }
}
