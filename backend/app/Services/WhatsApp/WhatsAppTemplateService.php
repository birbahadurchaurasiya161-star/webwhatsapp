<?php

namespace App\Services\WhatsApp;

use App\Models\User;
use App\Models\WhatsappAccount;
use App\Models\WhatsappTemplate;
use App\Services\WhatsApp\Data\TemplateDraft;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * WhatsApp message templates (Meta WABA पर) — sync, create, delete, और भेजने के लिए render।
 *
 * Status हमेशा Meta का (sync / create response / template webhook) — हम कभी खुद APPROVED नहीं लिखते।
 * सिर्फ़ APPROVED template भेजा जा सकता है।
 */
class WhatsAppTemplateService
{
    /** Create form में दिखने वाली languages (Meta supported codes का हिस्सा) */
    public const LANGUAGES = [
        'en' => 'English', 'en_US' => 'English (US)', 'en_GB' => 'English (UK)', 'hi' => 'Hindi', 'mr' => 'Marathi',
        'gu' => 'Gujarati', 'bn' => 'Bengali', 'pa' => 'Punjabi', 'ta' => 'Tamil', 'te' => 'Telugu', 'kn' => 'Kannada',
        'ml' => 'Malayalam', 'ur' => 'Urdu', 'ar' => 'Arabic', 'es' => 'Spanish', 'fr' => 'French', 'de' => 'German',
        'pt_BR' => 'Portuguese (BR)', 'id' => 'Indonesian',
    ];

    public function __construct(
        private readonly ProviderRegistry $providers,
        private readonly WhatsAppApiLogger $logger,
    ) {}

    /** @return array{created: int, updated: int, removed: int} */
    public function sync(WhatsappAccount $account): array
    {
        $snapshots = $this->guard(fn () => $this->logger->during('sync_templates', $account->id, fn () => $this->providers->for($account)->listTemplates($account)));
        $counts = ['created' => 0, 'updated' => 0, 'removed' => 0];

        DB::transaction(function () use ($account, $snapshots, &$counts) {
            $seen = [];
            foreach ($snapshots as $snap) {
                if ($snap->name === '' || $snap->language === '') {
                    continue;
                }
                $template = WhatsappTemplate::query()->firstOrNew(['whatsapp_account_id' => $account->id, 'name' => $snap->name, 'language' => $snap->language]);
                $template->tenant_id = $account->tenant_id;
                $template->fill([...$snap->toAttributes(), 'last_synced_at' => now()]);
                $counts[$template->exists ? 'updated' : 'created']++;
                $template->save();
                $seen[] = $template->id;
            }
            // Meta पर नहीं रहे (WhatsApp Manager से हटाए गए) → यहाँ भी हटाओ
            $counts['removed'] = WhatsappTemplate::query()->where('whatsapp_account_id', $account->id)->whereNotIn('id', $seen)->delete();
        });

        return $counts;
    }

    /**
     * @param  array<string, mixed>  $input  validated form (name, language, category, header, body, footer, buttons)
     */
    public function create(WhatsappAccount $account, User $by, array $input): WhatsappTemplate
    {
        $components = $this->buildComponents($input);
        $name = (string) $input['name'];
        $language = (string) $input['language'];

        if (WhatsappTemplate::query()->where('whatsapp_account_id', $account->id)->where('name', $name)->where('language', $language)->exists()) {
            throw ValidationException::withMessages(['name' => 'A template with this name and language already exists. Use a different name.']);
        }

        $snap = $this->guard(fn () => $this->logger->during('create_template', $account->id, fn () => $this->providers->for($account)->createTemplate(
            $account,
            new TemplateDraft($name, $language, (string) $input['category'], $components, (bool) ($input['allow_category_change'] ?? true)),
        )));

        return WhatsappTemplate::create([
            ...$snap->toAttributes(),
            'tenant_id' => $account->tenant_id,
            'whatsapp_account_id' => $account->id,
            'created_by' => $by->getKey(),
            'last_synced_at' => now(),
        ]);
    }

    public function delete(WhatsappTemplate $template): void
    {
        $account = $template->account;
        $this->guard(fn () => $this->logger->during('delete_template', $account->id, fn () => $this->providers->for($account)->deleteTemplate($account, $template->name, $template->provider_template_id)));
        $template->delete();
    }

    // ───────────────────────── Create: form → Meta components ─────────────────────────

    /**
     * Meta के template rules (Cloud API "Message templates" docs):
     *  header TEXT ≤ 60 chars, ≤ 1 variable · body ≤ 1024, variables {{1}}..{{n}} क्रम से, शुरू / अंत में variable नहीं ·
     *  footer ≤ 60, variable नहीं · buttons ≤ 10 (quick replies एक साथ), URL ≤ 2, phone ≤ 1, text ≤ 25 ·
     *  हर variable का example ज़रूरी (review के लिए)।
     *
     * @param  array<string, mixed>  $in
     * @return list<array<string, mixed>>
     */
    public function buildComponents(array $in): array
    {
        $errors = [];
        $components = [];

        $header = $in['header'] ?? null;
        if (($header['format'] ?? 'NONE') === 'TEXT') {
            $text = trim((string) ($header['text'] ?? ''));
            $vars = $this->variables($text);
            if ($text === '' || mb_strlen($text) > 60) {
                $errors['header.text'] = 'Header text is required and can be at most 60 characters.';
            } elseif (count($vars) > 1 || ($vars && $vars !== [1])) {
                $errors['header.text'] = 'The header can have only one variable, written as {{1}}.';
            } elseif ($vars && blank($header['example'] ?? null)) {
                $errors['header.example'] = 'Add an example value for the header variable (Meta needs it for review).';
            }
            $components[] = array_filter(['type' => 'HEADER', 'format' => 'TEXT', 'text' => $text, 'example' => $vars ? ['header_text' => [(string) $header['example']]] : null]);
        }

        $body = trim((string) ($in['body']['text'] ?? ''));
        $vars = $this->variables($body);
        $examples = array_values(array_map('strval', (array) ($in['body']['examples'] ?? [])));
        if ($body === '' || mb_strlen($body) > 1024) {
            $errors['body.text'] = 'Body text is required and can be at most 1,024 characters.';
        } elseif ($vars && $vars !== range(1, count($vars))) {
            $errors['body.text'] = 'Number the variables in order without gaps: {{1}}, {{2}}, {{3}} …';
        } elseif ($vars && (preg_match('/^\{\{\d+\}\}/', $body) || preg_match('/\{\{\d+\}\}$/', $body))) {
            $errors['body.text'] = 'Meta does not allow a variable at the very start or end of the body. Add some text around it.';
        } elseif (count(array_filter($examples, 'filled')) < count($vars)) {
            $errors['body.examples'] = 'Add an example value for every body variable (Meta needs them for review).';
        }
        $components[] = array_filter(['type' => 'BODY', 'text' => $body, 'example' => $vars ? ['body_text' => [array_slice($examples, 0, count($vars))]] : null]);

        $footer = trim((string) ($in['footer']['text'] ?? ''));
        if ($footer !== '') {
            if (mb_strlen($footer) > 60 || $this->variables($footer)) {
                $errors['footer.text'] = 'The footer can be at most 60 characters and cannot contain variables.';
            }
            $components[] = ['type' => 'FOOTER', 'text' => $footer];
        }

        $buttons = array_values((array) ($in['buttons'] ?? []));
        if ($buttons) {
            $quick = [];
            $cta = [];
            foreach ($buttons as $i => $b) {
                $type = strtoupper((string) ($b['type'] ?? ''));
                $text = trim((string) ($b['text'] ?? ''));
                if ($text === '' || mb_strlen($text) > 25) {
                    $errors["buttons.{$i}.text"] = 'Button text is required and can be at most 25 characters.';
                }
                if ($type === 'QUICK_REPLY') {
                    $quick[] = ['type' => 'QUICK_REPLY', 'text' => $text];
                } elseif ($type === 'URL') {
                    $url = trim((string) ($b['url'] ?? ''));
                    $urlVars = $this->variables($url);
                    if (! preg_match('~^https?://[^\s{}]+(\{\{1\}\})?$~i', $url) || count($urlVars) > 1) {
                        $errors["buttons.{$i}.url"] = 'Enter a full http(s) URL. A variable is allowed only once, at the end: https://example.com/order/{{1}}';
                    } elseif ($urlVars && blank($b['example'] ?? null)) {
                        $errors["buttons.{$i}.example"] = 'Add an example value for the URL variable.';
                    }
                    $cta[] = array_filter(['type' => 'URL', 'text' => $text, 'url' => $url, 'example' => $urlVars ? [str_replace('{{1}}', ltrim((string) ($b['example'] ?? ''), '/'), $url)] : null]);
                } elseif ($type === 'PHONE_NUMBER') {
                    $phone = preg_replace('/[\s\-()]/', '', (string) ($b['phone_number'] ?? ''));
                    if (! preg_match('/^\+[1-9]\d{6,14}$/', (string) $phone)) {
                        $errors["buttons.{$i}.phone_number"] = 'Enter the phone number with country code, e.g. +919876543210.';
                    }
                    $cta[] = ['type' => 'PHONE_NUMBER', 'text' => $text, 'phone_number' => $phone];
                } else {
                    $errors["buttons.{$i}.type"] = 'Choose Quick reply, Visit website or Call phone number.';
                }
            }
            $urlCount = count(array_filter($cta, fn ($b) => $b['type'] === 'URL'));
            $phoneCount = count($cta) - $urlCount;
            if (count($buttons) > 10 || $urlCount > 2 || $phoneCount > 1) {
                $errors['buttons'] = 'Meta allows up to 10 buttons in total, with at most 2 website buttons and 1 phone button.';
            }
            // Meta: quick replies एक group में (CTA के साथ मिले-जुले नहीं)
            $components[] = ['type' => 'BUTTONS', 'buttons' => [...$quick, ...$cta]];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return $components;
    }

    // ───────────────────────── Send: template + values → Meta send components ─────────────────────────

    /**
     * Template की ज़रूरतें (UI form / validation के लिए)
     *
     * @return array{header_format: string|null, header_text: string|null, header_variables: int, body: string, body_variables: int, footer: string|null, buttons: list<array{type: string, text: string, url?: string, phone_number?: string, needs_value: bool}>, sendable: bool, unsupported_reason: string|null}
     */
    public function describe(WhatsappTemplate $template): array
    {
        $c = collect($template->components ?? [])->keyBy(fn ($x) => strtoupper((string) ($x['type'] ?? '')));
        $header = $c->get('HEADER');
        $format = $header ? strtoupper((string) ($header['format'] ?? 'TEXT')) : null;
        $body = (string) ($c->get('BODY')['text'] ?? '');
        $buttons = array_map(function ($b) {
            $type = strtoupper((string) ($b['type'] ?? ''));

            return array_filter([
                'type' => $type,
                'text' => (string) ($b['text'] ?? ''),
                'url' => $b['url'] ?? null,
                'phone_number' => $b['phone_number'] ?? null,
                'needs_value' => ($type === 'URL' && str_contains((string) ($b['url'] ?? ''), '{{1}}')) || $type === 'COPY_CODE',
            ], fn ($v) => $v !== null);
        }, array_values((array) ($c->get('BUTTONS')['buttons'] ?? [])));

        $unsupported = match (true) {
            strtoupper((string) $template->category) === 'AUTHENTICATION' => 'Authentication (one-time password) templates are sent by your app’s login flow, not from the inbox.',
            in_array($format, ['LOCATION'], true) => 'Templates with a location header are not supported yet.',
            collect($buttons)->contains(fn ($b) => in_array($b['type'], ['FLOW', 'OTP', 'MPM', 'CATALOG', 'SPM'], true)) => 'This template uses a button type (flow / catalog) that the inbox cannot send yet.',
            $c->has('CAROUSEL') || $c->has('LIMITED_TIME_OFFER') => 'Carousel and limited-time-offer templates are not supported yet.',
            default => null,
        };

        return [
            'header_format' => $format,
            'header_text' => $format === 'TEXT' ? (string) ($header['text'] ?? '') : null,
            'header_variables' => $format === 'TEXT' ? count($this->variables((string) ($header['text'] ?? ''))) : 0,
            'body' => $body,
            'body_variables' => count($this->variables($body)),
            'footer' => isset($c['FOOTER']['text']) ? (string) $c['FOOTER']['text'] : null,
            'buttons' => $buttons,
            'sendable' => strtoupper((string) $template->status) === 'APPROVED' && $unsupported === null,
            'unsupported_reason' => $unsupported,
        ];
    }

    /**
     * @param  array{header_text?: string|null, body?: list<string>, buttons?: array<int|string, string>}  $values
     * @return array{components: list<array<string, mixed>>, header: string|null, body: string, footer: string|null, buttons: list<string>, header_format: string|null}
     */
    public function prepareSend(WhatsappTemplate $template, array $values, bool $hasHeaderFile): array
    {
        if (strtoupper((string) $template->status) !== 'APPROVED') {
            throw ValidationException::withMessages(['template' => 'Only templates approved by Meta can be sent. This template is '.strtolower((string) $template->status).'.']);
        }
        $d = $this->describe($template);
        if ($d['unsupported_reason']) {
            throw ValidationException::withMessages(['template' => $d['unsupported_reason']]);
        }

        $errors = [];
        $components = [];
        $headerText = null;

        if ($d['header_format'] === 'TEXT') {
            $headerText = $d['header_text'];
            if ($d['header_variables'] > 0) {
                $v = $this->param((string) ($values['header_text'] ?? ''), 60);
                if ($v === null) {
                    $errors['header_text'] = 'Fill in the header variable (one line, up to 60 characters).';
                } else {
                    $headerText = str_replace('{{1}}', $v, (string) $headerText);
                    $components[] = ['type' => 'header', 'parameters' => [['type' => 'text', 'text' => $v]]];
                }
            }
        } elseif (in_array($d['header_format'], ['IMAGE', 'VIDEO', 'DOCUMENT'], true)) {
            if (! $hasHeaderFile) {
                $errors['header_file'] = 'This template needs a '.strtolower($d['header_format']).' for its header. Attach one.';
            }
            // media id job में upload के बाद भरा जाएगा
            $components[] = ['type' => 'header', 'parameters' => [['type' => strtolower($d['header_format']), strtolower($d['header_format']) => ['id' => '__MEDIA_ID__']]]];
        }

        $body = $d['body'];
        if ($d['body_variables'] > 0) {
            $params = [];
            for ($i = 1; $i <= $d['body_variables']; $i++) {
                $v = $this->param((string) ($values['body'][$i - 1] ?? ''), 1024);
                if ($v === null) {
                    $errors["body.{$i}"] = "Fill in variable {{{$i}}} (no line breaks or tabs).";

                    continue;
                }
                $params[] = ['type' => 'text', 'text' => $v];
                $body = str_replace('{{'.$i.'}}', $v, $body);
            }
            $components[] = ['type' => 'body', 'parameters' => $params];
        }

        foreach ($d['buttons'] as $index => $b) {
            if (! $b['needs_value']) {
                continue;
            }
            $v = $this->param((string) ($values['buttons'][$index] ?? ''), $b['type'] === 'COPY_CODE' ? 15 : 2000);
            if ($v === null) {
                $errors["buttons.{$index}"] = "Fill in the value for the “{$b['text']}” button.";

                continue;
            }
            $components[] = $b['type'] === 'COPY_CODE'
                ? ['type' => 'button', 'sub_type' => 'copy_code', 'index' => (string) $index, 'parameters' => [['type' => 'coupon_code', 'coupon_code' => $v]]]
                : ['type' => 'button', 'sub_type' => 'url', 'index' => (string) $index, 'parameters' => [['type' => 'text', 'text' => $v]]];
        }

        if ($errors) {
            throw ValidationException::withMessages($errors);
        }

        return [
            'components' => $components,
            'header' => $headerText,
            'header_format' => $d['header_format'],
            'body' => $body,
            'footer' => $d['footer'],
            'buttons' => array_column($d['buttons'], 'text'),
        ];
    }

    // ───────────────────────── helpers ─────────────────────────

    /** @return list<int> {{n}} numbers, जिस क्रम में आए (unique) */
    private function variables(string $text): array
    {
        preg_match_all('/\{\{\s*(\d+)\s*\}\}/', $text, $m);

        return array_values(array_unique(array_map('intval', $m[1])));
    }

    /** Meta: parameter में newline / tab / 4+ spaces नहीं */
    private function param(string $value, int $max): ?string
    {
        $value = trim($value);
        if ($value === '' || mb_strlen($value) > $max || preg_match('/[\n\t]| {4,}/', $value)) {
            return null;
        }

        return $value;
    }

    private function guard(callable $fn): mixed
    {
        try {
            return $fn();
        } catch (WhatsAppProviderException $e) {
            throw ValidationException::withMessages(['template' => $e->getMessage()]);
        }
    }
}
