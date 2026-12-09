<?php

namespace App\Services\Designs;

use App\Models\Design;
use App\Models\LibraryAsset;
use App\Models\TenantAsset;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Design document — browser से आया JSON कभी सीधे save नहीं होता।
 * यहाँ हर field की जाँच होती है और सिर्फ़ जाने-पहचाने keys बचते हैं (normalize)।
 *
 * {
 *   "width": 1080, "height": 1080,
 *   "background": {"type": "color"|"gradient", "color": "#fff", "from": "#..", "to": "#..", "image": <asset ulid|null>},
 *   "elements": [
 *     {"id","type":"text","x","y","w","text","font","size","weight","color","align","italic","line_height","opacity"},
 *     {"id","type":"image","x","y","w","h","asset":<ulid|null>,"fit":"cover"|"contain","radius","role":"photo"|"logo","opacity"},
 *     {"id","type":"rect"|"ellipse","x","y","w","h","color","radius","opacity"}
 *   ]
 * }
 *
 * Images: सिर्फ़ इसी workspace के approved + stored assets (tenant scope से अपने-आप)।
 */
class DesignDocument
{
    public const MIN_SIZE = 100;

    public const MAX_SIZE = 4000;

    public const MAX_ELEMENTS = 80;

    /** कोई fallback नहीं — सिर्फ़ library के license-verified fonts */
    public const FALLBACK_FONTS = [];

    /** @return array<string, mixed> */
    public function validate(mixed $document): array
    {
        if (! is_array($document)) {
            throw ValidationException::withMessages(['document' => 'The design data is invalid.']);
        }

        $hex = 'regex:/^#[0-9a-fA-F]{6}$/';
        $num = fn (int|float $min, int|float $max) => ['required', 'numeric', "between:{$min},{$max}"];
        $big = self::MAX_SIZE * 3;
        $fonts = $this->fonts();

        $validator = Validator::make($document, [
            'width' => ['required', 'integer', 'between:'.self::MIN_SIZE.','.self::MAX_SIZE],
            'height' => ['required', 'integer', 'between:'.self::MIN_SIZE.','.self::MAX_SIZE],
            'background' => ['required', 'array'],
            'background.type' => ['required', Rule::in(['color', 'gradient'])],
            'background.color' => ['required', $hex],
            'background.from' => ['required_if:background.type,gradient', 'nullable', $hex],
            'background.to' => ['required_if:background.type,gradient', 'nullable', $hex],
            'background.image' => ['nullable', 'string', 'size:26'],
            'elements' => ['present', 'array', 'max:'.self::MAX_ELEMENTS],
            'elements.*' => ['array'],
            'elements.*.id' => ['required', 'string', 'regex:/^[A-Za-z0-9_-]{1,24}$/', 'distinct'],
            'elements.*.type' => ['required', Rule::in(['text', 'image', 'rect', 'ellipse'])],
            'elements.*.x' => $num(-$big, $big),
            'elements.*.y' => $num(-$big, $big),
            'elements.*.w' => $num(1, $big),
            'elements.*.h' => ['required_unless:elements.*.type,text', 'nullable', 'numeric', "between:1,{$big}"],
            'elements.*.opacity' => ['nullable', 'numeric', 'between:0,1'],
            // text
            'elements.*.text' => ['required_if:elements.*.type,text', 'nullable', 'string', 'max:1000'],
            'elements.*.font' => ['required_if:elements.*.type,text', 'nullable', Rule::in($fonts)],
            'elements.*.size' => ['required_if:elements.*.type,text', 'nullable', 'numeric', 'between:6,600'],
            'elements.*.weight' => ['nullable', Rule::in([400, 600, 700])],
            'elements.*.align' => ['nullable', Rule::in(['left', 'center', 'right'])],
            'elements.*.italic' => ['nullable', 'boolean'],
            'elements.*.line_height' => ['nullable', 'numeric', 'between:0.8,3'],
            'elements.*.color' => ['nullable', $hex],
            // image
            'elements.*.asset' => ['nullable', 'string', 'size:26'],
            'elements.*.fit' => ['nullable', Rule::in(['cover', 'contain'])],
            'elements.*.role' => ['nullable', Rule::in(['photo', 'logo'])],
            'elements.*.radius' => ['nullable', 'numeric', "between:0,{$big}"],
        ], [
            'elements.*.font.in' => 'Choose a font from the library.',
            'elements.max' => 'A design can have at most '.self::MAX_ELEMENTS.' elements.',
        ]);
        $data = $validator->validate();

        $doc = [
            'width' => (int) $data['width'],
            'height' => (int) $data['height'],
            'background' => [
                'type' => $data['background']['type'],
                'color' => strtolower($data['background']['color']),
                'from' => isset($data['background']['from']) ? strtolower($data['background']['from']) : null,
                'to' => isset($data['background']['to']) ? strtolower($data['background']['to']) : null,
                'image' => $data['background']['image'] ?? null,
            ],
            'elements' => array_map(fn (array $e) => $this->element($e), array_values($data['elements'])),
        ];

        $this->checkAssets($doc);

        return $doc;
    }

    /** Library के approved fonts (+ fallback) */
    public function fonts(): array
    {
        $families = LibraryAsset::query()->visibleToTenants()->where('type', 'font')->get()
            ->map(fn (LibraryAsset $f) => $f->content['family'] ?? $f->title)->all();

        return array_values(array_unique([...$families, ...self::FALLBACK_FONTS]));
    }

    private function element(array $e): array
    {
        $r = fn ($v) => round((float) $v, 2);
        $base = ['id' => $e['id'], 'type' => $e['type'], 'x' => $r($e['x']), 'y' => $r($e['y']), 'w' => $r($e['w']), 'opacity' => isset($e['opacity']) ? $r($e['opacity']) : 1];

        return match ($e['type']) {
            'text' => [...$base,
                'text' => (string) $e['text'],
                'font' => $e['font'],
                'size' => $r($e['size']),
                'weight' => (int) ($e['weight'] ?? 400),
                'color' => strtolower($e['color'] ?? '#111827'),
                'align' => $e['align'] ?? 'left',
                'italic' => (bool) ($e['italic'] ?? false),
                'line_height' => $r($e['line_height'] ?? 1.2),
            ],
            'image' => [...$base,
                'h' => $r($e['h']),
                'asset' => $e['asset'] ?? null,
                'fit' => $e['fit'] ?? 'cover',
                'role' => $e['role'] ?? 'photo',
                'radius' => $r($e['radius'] ?? 0),
            ],
            default => [...$base,
                'h' => $r($e['h']),
                'color' => strtolower($e['color'] ?? '#e2e8f0'),
                'radius' => $e['type'] === 'rect' ? $r($e['radius'] ?? 0) : 0,
            ],
        };
    }

    /** सिर्फ़ इसी workspace के approved, stored images (tenant scope query पर अपने-आप) */
    private function checkAssets(array $doc): void
    {
        $ids = Design::referencedAssets($doc);
        if ($ids === []) {
            return;
        }
        $found = TenantAsset::query()->whereIn('ulid', $ids)
            ->where('status', LibraryAsset::STATUS_APPROVED)->whereNotNull('file_path')
            ->pluck('ulid')->all();
        if ($missing = array_diff($ids, $found)) {
            throw ValidationException::withMessages([
                'document' => 'Some images are not available (only approved images from your library can be used): '.implode(', ', $missing),
            ]);
        }
    }
}
