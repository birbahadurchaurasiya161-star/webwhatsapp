<?php

namespace Database\Seeders;

use App\Models\AssetSource;
use App\Models\LibraryAsset;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;

/**
 * Free assets library का system data (हर environment में):
 *  - asset sources + उनकी license / API terms (2026-12-09 को official pages पढ़कर verify की गईं)
 *  - Google Fonts (हर font का license google/fonts repo के METADATA.pb से — सभी OFL)
 *  - Platform के अपने templates (इसी project के लिए बनाए गए original designs)
 *
 * दोबारा चलाने पर: admin के फ़ैसले (verified / enabled / status) नहीं बदलते — सिर्फ़ नए rows बनते हैं
 * और source का descriptive text update होता है।
 */
class AssetLibrarySeeder extends Seeder
{
    public const VERIFIED_ON = '2026-12-09 00:00:00';

    public function run(): void
    {
        foreach ($this->sources() as $data) {
            $verification = [
                'license_verified_at' => $data['license_verified'] ? Carbon::parse(self::VERIFIED_ON) : null,
                'api_terms_verified_at' => $data['api_terms_verified'] ? Carbon::parse(self::VERIFIED_ON) : null,
                'verification_notes' => $data['notes'],
                'is_enabled' => $data['enabled'],
            ];
            unset($data['license_verified'], $data['api_terms_verified'], $data['notes'], $data['enabled']);

            $source = AssetSource::query()->firstOrNew(['key' => $data['key']]);
            $source->fill($data);
            if (! $source->exists) {
                $source->fill($verification);
            }
            $source->save();
        }

        $fonts = AssetSource::byKey('google_fonts');
        foreach ($this->fonts() as [$family, $dir, $category]) {
            LibraryAsset::query()->firstOrCreate(
                ['asset_source_id' => $fonts->id, 'source_asset_id' => $dir],
                [
                    'type' => 'font',
                    'title' => $family,
                    'tags' => [$category],
                    'source_url' => 'https://fonts.google.com/specimen/'.str_replace(' ', '+', $family),
                    'license_name' => 'SIL Open Font License 1.1',
                    'license_url' => "https://github.com/google/fonts/blob/main/ofl/{$dir}/OFL.txt",
                    'commercial_use' => true,
                    'content' => ['family' => $family, 'category' => $category, 'weights' => $family === 'Lato' ? [400, 700] : [400, 600, 700]],
                    'status' => LibraryAsset::STATUS_APPROVED,
                    'reviewed_at' => now(),
                ],
            );
        }

        $platform = AssetSource::byKey('platform');
        foreach ($this->templates() as $slug => [$type, $title, $description, $tags, $content]) {
            LibraryAsset::query()->firstOrCreate(
                ['asset_source_id' => $platform->id, 'source_asset_id' => $slug],
                [
                    'type' => $type,
                    'title' => $title,
                    'description' => $description,
                    'tags' => $tags,
                    'source_url' => 'platform://templates/'.$slug,
                    'author_name' => 'Platform design team',
                    'license_name' => 'Platform template license',
                    'license_url' => 'platform://licenses/templates',
                    'commercial_use' => true,
                    'width' => $content['width'],
                    'height' => $content['height'],
                    'content' => $content,
                    'status' => LibraryAsset::STATUS_APPROVED,
                    'reviewed_at' => now(),
                ],
            );
        }
    }

    /** @return list<array<string, mixed>> */
    private function sources(): array
    {
        return [
            [
                'key' => 'pexels',
                'name' => 'Pexels',
                'kind' => AssetSource::KIND_STOCK_API,
                'asset_types' => ['image'],
                'website_url' => 'https://www.pexels.com',
                'license_name' => 'Pexels License',
                'license_url' => 'https://www.pexels.com/license/',
                'license_summary' => 'Photos can be downloaded and used for free, including commercially, and may be modified. Attribution is not required by the license, but the Pexels API guidelines require a visible link to Pexels and photographer credit wherever API results are shown.',
                'commercial_use' => true,
                'attribution_required' => true,
                'restrictions' => [
                    'Identifiable people may not appear in a bad light or in an offensive way',
                    'Do not sell unaltered copies (posters, prints, physical products) without modifying them',
                    'Do not imply endorsement of your product by people or brands shown',
                    'Do not redistribute or sell the photos on other stock photo or wallpaper platforms',
                    'Do not use the photos as part of a trademark, business name or service mark',
                ],
                'api_rules' => [
                    'Show a prominent link to Pexels wherever search results are shown',
                    'Credit the photographer ("Photo by NAME on Pexels") with a link where possible',
                    'Do not copy or replicate core Pexels functionality (e.g. a wallpaper app)',
                    'Default rate limit: 200 requests per hour, 20,000 per month',
                ],
                'storage_mode' => 'download',
                'license_verified' => true,
                'api_terms_verified' => true,
                'notes' => 'Verified 2026-12-09 from https://www.pexels.com/license/ and https://www.pexels.com/api/documentation/ (Guidelines). The API guidelines do not mention hotlinking or caching rules; files are saved only into the workspace that chose them.',
                'enabled' => false,
            ],
            [
                'key' => 'unsplash',
                'name' => 'Unsplash',
                'kind' => AssetSource::KIND_STOCK_API,
                'asset_types' => ['image'],
                'website_url' => 'https://unsplash.com',
                'license_name' => 'Unsplash License',
                'license_url' => 'https://unsplash.com/license',
                'license_summary' => 'Photos can be used for free for commercial and non-commercial purposes without permission. The license does not require attribution, but the Unsplash API Terms (section 9) require apps to credit the photographer and Unsplash with links.',
                'commercial_use' => true,
                'attribution_required' => true,
                'restrictions' => [
                    'Images cannot be sold without significant modification',
                    'Do not compile Unsplash images to replicate a similar or competing service',
                    'Machine learning / AI use and identifying people need a separate agreement with Unsplash',
                ],
                'api_rules' => [
                    'Hotlink: use the image URLs returned by the API directly; do not re-host the files',
                    'Keep the ixid parameter when resizing image URLs',
                    'Trigger the photo\'s download_location endpoint every time a photo is downloaded / used',
                    'Credit "Photo by NAME on Unsplash" linking the photographer profile and Unsplash with utm_source=APP&utm_medium=referral',
                    'Rate limit: 50 requests per hour (demo), 1,000 per hour after production approval',
                ],
                'storage_mode' => 'hotlink',
                'license_verified' => true,
                'api_terms_verified' => true,
                'notes' => 'Verified 2026-12-09 from https://unsplash.com/license, https://unsplash.com/api-terms, https://unsplash.com/documentation and https://help.unsplash.com/en/articles/2511315-guideline-attribution.',
                'enabled' => false,
            ],
            [
                'key' => 'pixabay',
                'name' => 'Pixabay',
                'kind' => AssetSource::KIND_STOCK_API,
                'asset_types' => ['image', 'illustration'],
                'website_url' => 'https://pixabay.com',
                'license_name' => 'Pixabay Content License',
                'license_url' => 'https://pixabay.com/service/license-summary/',
                'license_summary' => 'Content can be used for free for commercial and non-commercial purposes and modified; attribution is not required. Content published before 9 January 2019 is CC0.',
                'commercial_use' => true,
                'attribution_required' => false,
                'restrictions' => [
                    'Do not sell or distribute content on a standalone basis (unaltered, e.g. stock sites, prints, wallpapers, merchandise)',
                    'Do not use content showing trademarks, logos or brands commercially in relation to goods and services',
                    'Do not use content with recognisable people in immoral, illegal or misleading ways',
                    'Do not use content as part of a trademark, business name or service mark',
                    'No bulk or systematic copying; no data mining or machine learning use',
                ],
                'api_rules' => [
                    'NOT VERIFIED: https://pixabay.com/api/docs/ could not be read on 2026-12-09 (HTTP 429). Read it and confirm hotlinking, caching and rate-limit rules before verifying the API terms.',
                ],
                'storage_mode' => 'download',
                'license_verified' => true,
                'api_terms_verified' => false,
                'notes' => 'Content license verified 2026-12-09 from https://pixabay.com/service/license-summary/ and https://pixabay.com/service/terms/ (last updated 20 October 2026). API documentation not verified — the source stays off until an admin verifies the API terms.',
                'enabled' => false,
            ],
            [
                'key' => 'google_fonts',
                'name' => 'Google Fonts',
                'kind' => AssetSource::KIND_BUNDLED,
                'asset_types' => ['font'],
                'website_url' => 'https://fonts.google.com',
                'license_name' => 'SIL Open Font License 1.1 (per font)',
                'license_url' => 'https://openfontlicense.org/',
                'license_summary' => 'Google Fonts are open source and free, and may be used commercially, in logos and on any surface. Each font listed here is under the SIL Open Font License 1.1, checked in its METADATA.pb in the google/fonts repository.',
                'commercial_use' => true,
                'attribution_required' => false,
                'restrictions' => [
                    'Do not sell the font files by themselves',
                    'When redistributing font files, include the copyright notice and the OFL text',
                    'Modified fonts may not use a Reserved Font Name',
                ],
                'api_rules' => ['Fonts are loaded from the Google Fonts CSS API in the browser'],
                'storage_mode' => 'bundled',
                'license_verified' => true,
                'api_terms_verified' => false,
                'notes' => 'Verified 2026-12-09 from https://fonts.google.com/faq, https://openfontlicense.org/ and each font\'s METADATA.pb in https://github.com/google/fonts.',
                'enabled' => true,
            ],
            [
                'key' => 'lucide',
                'name' => 'Lucide Icons',
                'kind' => AssetSource::KIND_BUNDLED,
                'asset_types' => ['icon'],
                'website_url' => 'https://lucide.dev',
                'license_name' => 'ISC License (Feather-derived icons: MIT)',
                'license_url' => 'https://lucide.dev/license',
                'license_summary' => 'Free to use, copy and modify for any purpose including commercial use. The copyright and permission notice must be kept with copies; downloaded SVGs include it as a comment.',
                'commercial_use' => true,
                'attribution_required' => false,
                'restrictions' => ['Keep the ISC / MIT copyright and permission notice with copies of the icons'],
                'api_rules' => ['Bundled with the app (npm package lucide-static)'],
                'storage_mode' => 'bundled',
                'license_verified' => true,
                'api_terms_verified' => false,
                'notes' => 'Verified 2026-12-09 from https://lucide.dev/license and the LICENSE file shipped in lucide-static.',
                'enabled' => true,
            ],
            [
                'key' => 'platform',
                'name' => 'Platform templates & uploads',
                'kind' => AssetSource::KIND_PLATFORM,
                'asset_types' => ['banner_template', 'social_template', 'whatsapp_template', 'image', 'illustration'],
                'website_url' => 'platform://templates',
                'license_name' => 'Platform template license',
                'license_url' => 'platform://licenses/templates',
                'license_summary' => 'Templates were designed for this platform. Workspaces may use and edit them for their own business marketing, including commercially. Each admin-uploaded asset carries its own source URL and license.',
                'commercial_use' => true,
                'attribution_required' => false,
                'restrictions' => ['Do not resell the templates themselves as templates'],
                'api_rules' => null,
                'storage_mode' => 'bundled',
                'license_verified' => true,
                'api_terms_verified' => false,
                'notes' => 'Original designs created for this platform (2026-12-09). Admin uploads must include their own source URL and license.',
                'enabled' => true,
            ],
        ];
    }

    /** [family, google/fonts directory, category] — सभी ofl/ में (METADATA.pb: license "OFL") */
    private function fonts(): array
    {
        return [
            ['Inter', 'inter', 'sans-serif'],
            ['Roboto', 'roboto', 'sans-serif'],
            ['Poppins', 'poppins', 'sans-serif'],
            ['Montserrat', 'montserrat', 'sans-serif'],
            ['Open Sans', 'opensans', 'sans-serif'],
            ['Lato', 'lato', 'sans-serif'],
            ['Oswald', 'oswald', 'sans-serif'],
            ['Raleway', 'raleway', 'sans-serif'],
            ['Playfair Display', 'playfairdisplay', 'serif'],
            ['Noto Sans Devanagari', 'notosansdevanagari', 'sans-serif'],
            ['Hind', 'hind', 'sans-serif'],
            ['Mukta', 'mukta', 'sans-serif'],
        ];
    }

    /**
     * Template layout (frontend canvas पर render होता है):
     *  width/height, background {type: color|gradient, color | from,to}, photo slot {x,y,w,h,radius} (optional),
     *  layers: rect {x,y,w,h,color,radius,opacity} | circle {cx,cy,r,color,opacity} |
     *          text {key,label,text,x,y,w,size,weight,color,align,font,lines}
     *
     * @return array<string, array{0: string, 1: string, 2: string, 3: list<string>, 4: array<string, mixed>}>
     */
    private function templates(): array
    {
        $t = fn (string $key, string $label, string $text, array $style) => ['type' => 'text', 'key' => $key, 'label' => $label, 'text' => $text, 'align' => 'left', 'weight' => 700, 'lines' => 2, ...$style];

        return [
            'banner-grand-opening' => ['banner_template', 'Grand opening banner', 'Website / Facebook banner with a photo on the right.', ['opening', 'store', 'launch'], [
                'width' => 1200, 'height' => 628,
                'background' => ['type' => 'gradient', 'from' => '#0f172a', 'to' => '#155e75'],
                'photo' => ['x' => 640, 'y' => 0, 'w' => 560, 'h' => 628, 'radius' => 0],
                'layers' => [
                    ['type' => 'rect', 'x' => 64, 'y' => 96, 'w' => 72, 'h' => 8, 'color' => '#22d3ee', 'radius' => 4],
                    $t('eyebrow', 'Small heading', 'NOW OPEN', ['x' => 64, 'y' => 128, 'w' => 520, 'size' => 26, 'color' => '#67e8f9', 'font' => 'Montserrat', 'lines' => 1]),
                    $t('headline', 'Headline', 'Grand Opening of Our New Store', ['x' => 64, 'y' => 180, 'w' => 540, 'size' => 60, 'color' => '#ffffff', 'font' => 'Poppins', 'lines' => 3]),
                    $t('details', 'Details', 'Visit us this weekend for opening-day offers.', ['x' => 64, 'y' => 420, 'w' => 520, 'size' => 26, 'weight' => 400, 'color' => '#cbd5e1', 'font' => 'Inter', 'lines' => 2]),
                    ['type' => 'rect', 'x' => 64, 'y' => 510, 'w' => 260, 'h' => 64, 'color' => '#22d3ee', 'radius' => 32],
                    $t('cta', 'Button text', 'Get directions', ['x' => 64, 'y' => 528, 'w' => 260, 'size' => 24, 'color' => '#0f172a', 'font' => 'Poppins', 'align' => 'center', 'lines' => 1]),
                ],
            ]],
            'banner-festive-sale' => ['banner_template', 'Festive sale banner', 'Warm festive sale banner, no photo needed.', ['sale', 'festival', 'discount'], [
                'width' => 1200, 'height' => 628,
                'background' => ['type' => 'gradient', 'from' => '#9a3412', 'to' => '#f59e0b'],
                'layers' => [
                    ['type' => 'circle', 'cx' => 1080, 'cy' => 90, 'r' => 210, 'color' => '#fde68a', 'opacity' => 0.25],
                    ['type' => 'circle', 'cx' => 120, 'cy' => 600, 'r' => 160, 'color' => '#fff7ed', 'opacity' => 0.15],
                    $t('headline', 'Headline', 'Festive Sale', ['x' => 100, 'y' => 150, 'w' => 1000, 'size' => 96, 'color' => '#ffffff', 'font' => 'Playfair Display', 'align' => 'center', 'lines' => 1]),
                    $t('offer', 'Offer', 'Up to 50% off on everything', ['x' => 100, 'y' => 290, 'w' => 1000, 'size' => 44, 'weight' => 600, 'color' => '#fff7ed', 'font' => 'Poppins', 'align' => 'center', 'lines' => 1]),
                    ['type' => 'rect', 'x' => 430, 'y' => 410, 'w' => 340, 'h' => 72, 'color' => '#ffffff', 'radius' => 36],
                    $t('cta', 'Button text', 'Shop now', ['x' => 430, 'y' => 430, 'w' => 340, 'size' => 28, 'color' => '#9a3412', 'font' => 'Poppins', 'align' => 'center', 'lines' => 1]),
                    $t('dates', 'Dates', 'Offer valid till Sunday', ['x' => 100, 'y' => 530, 'w' => 1000, 'size' => 22, 'weight' => 400, 'color' => '#ffedd5', 'font' => 'Inter', 'align' => 'center', 'lines' => 1]),
                ],
            ]],
            'banner-service-header' => ['banner_template', 'Service header (1500×500)', 'Wide header for a website or social profile cover.', ['service', 'cover', 'header'], [
                'width' => 1500, 'height' => 500,
                'background' => ['type' => 'color', 'color' => '#f8fafc'],
                'photo' => ['x' => 900, 'y' => 40, 'w' => 560, 'h' => 420, 'radius' => 24],
                'layers' => [
                    ['type' => 'rect', 'x' => 0, 'y' => 0, 'w' => 24, 'h' => 500, 'color' => '#2563eb'],
                    $t('headline', 'Headline', 'Fast, friendly home services', ['x' => 90, 'y' => 110, 'w' => 760, 'size' => 64, 'color' => '#0f172a', 'font' => 'Montserrat', 'lines' => 2]),
                    $t('details', 'Details', 'Book a visit in minutes — plumbing, electrical and repairs.', ['x' => 90, 'y' => 290, 'w' => 720, 'size' => 28, 'weight' => 400, 'color' => '#475569', 'font' => 'Inter', 'lines' => 2]),
                    $t('contact', 'Contact', 'Call +91 00000 00000', ['x' => 90, 'y' => 400, 'w' => 720, 'size' => 28, 'color' => '#2563eb', 'font' => 'Inter', 'lines' => 1]),
                ],
            ]],
            'social-product-spotlight' => ['social_template', 'Product spotlight post', 'Square post with a large product photo.', ['product', 'instagram', 'facebook'], [
                'width' => 1080, 'height' => 1080,
                'background' => ['type' => 'color', 'color' => '#ffffff'],
                'photo' => ['x' => 60, 'y' => 60, 'w' => 960, 'h' => 700, 'radius' => 32],
                'layers' => [
                    $t('headline', 'Product name', 'New Arrival', ['x' => 60, 'y' => 800, 'w' => 680, 'size' => 64, 'color' => '#111827', 'font' => 'Poppins', 'lines' => 1]),
                    $t('details', 'Details', 'Handmade, limited stock', ['x' => 60, 'y' => 890, 'w' => 680, 'size' => 34, 'weight' => 400, 'color' => '#6b7280', 'font' => 'Inter', 'lines' => 2]),
                    ['type' => 'rect', 'x' => 760, 'y' => 810, 'w' => 260, 'h' => 120, 'color' => '#111827', 'radius' => 24],
                    $t('price', 'Price', '₹999', ['x' => 760, 'y' => 840, 'w' => 260, 'size' => 52, 'color' => '#ffffff', 'font' => 'Poppins', 'align' => 'center', 'lines' => 1]),
                ],
            ]],
            'social-tip-card' => ['social_template', 'Tip / quote card', 'Text-only square post for tips, quotes or announcements.', ['tip', 'quote', 'announcement'], [
                'width' => 1080, 'height' => 1080,
                'background' => ['type' => 'gradient', 'from' => '#312e81', 'to' => '#6d28d9'],
                'layers' => [
                    $t('eyebrow', 'Label', 'TIP OF THE DAY', ['x' => 100, 'y' => 180, 'w' => 880, 'size' => 32, 'color' => '#c4b5fd', 'font' => 'Montserrat', 'lines' => 1]),
                    $t('headline', 'Message', 'Reply to every customer within 5 minutes — speed wins sales.', ['x' => 100, 'y' => 280, 'w' => 880, 'size' => 72, 'color' => '#ffffff', 'font' => 'Playfair Display', 'lines' => 5]),
                    ['type' => 'rect', 'x' => 100, 'y' => 860, 'w' => 120, 'h' => 6, 'color' => '#c4b5fd', 'radius' => 3],
                    $t('brand', 'Business name', 'Your Business', ['x' => 100, 'y' => 890, 'w' => 880, 'size' => 34, 'weight' => 600, 'color' => '#ede9fe', 'font' => 'Inter', 'lines' => 1]),
                ],
            ]],
            'social-story-offer' => ['social_template', 'Story offer (1080×1920)', 'Vertical story for Instagram / Facebook stories.', ['story', 'offer', 'vertical'], [
                'width' => 1080, 'height' => 1920,
                'background' => ['type' => 'gradient', 'from' => '#be123c', 'to' => '#f43f5e'],
                'photo' => ['x' => 90, 'y' => 520, 'w' => 900, 'h' => 900, 'radius' => 450],
                'layers' => [
                    $t('eyebrow', 'Label', 'LIMITED TIME', ['x' => 90, 'y' => 200, 'w' => 900, 'size' => 40, 'color' => '#fecdd3', 'font' => 'Montserrat', 'align' => 'center', 'lines' => 1]),
                    $t('headline', 'Offer', 'Flat 30% Off', ['x' => 90, 'y' => 280, 'w' => 900, 'size' => 110, 'color' => '#ffffff', 'font' => 'Oswald', 'align' => 'center', 'lines' => 1]),
                    $t('details', 'Details', 'Swipe up or message us to order', ['x' => 90, 'y' => 1500, 'w' => 900, 'size' => 44, 'weight' => 600, 'color' => '#ffffff', 'font' => 'Poppins', 'align' => 'center', 'lines' => 2]),
                    $t('code', 'Code', 'Use code SAVE30', ['x' => 90, 'y' => 1680, 'w' => 900, 'size' => 36, 'weight' => 400, 'color' => '#ffe4e6', 'font' => 'Inter', 'align' => 'center', 'lines' => 1]),
                ],
            ]],
            'whatsapp-offer-card' => ['whatsapp_template', 'WhatsApp offer card', 'Square image to send with a WhatsApp promotional message.', ['whatsapp', 'offer', 'promotion'], [
                'width' => 1080, 'height' => 1080,
                'background' => ['type' => 'color', 'color' => '#ecfdf5'],
                'photo' => ['x' => 540, 'y' => 0, 'w' => 540, 'h' => 1080, 'radius' => 0],
                'layers' => [
                    ['type' => 'rect', 'x' => 0, 'y' => 0, 'w' => 540, 'h' => 1080, 'color' => '#065f46'],
                    $t('eyebrow', 'Label', 'SPECIAL OFFER', ['x' => 60, 'y' => 160, 'w' => 440, 'size' => 30, 'color' => '#6ee7b7', 'font' => 'Montserrat', 'lines' => 1]),
                    $t('headline', 'Headline', 'Buy 1 Get 1 Free', ['x' => 60, 'y' => 230, 'w' => 440, 'size' => 76, 'color' => '#ffffff', 'font' => 'Poppins', 'lines' => 3]),
                    $t('details', 'Details', 'This week only, at all our stores.', ['x' => 60, 'y' => 560, 'w' => 440, 'size' => 32, 'weight' => 400, 'color' => '#d1fae5', 'font' => 'Inter', 'lines' => 3]),
                    ['type' => 'rect', 'x' => 60, 'y' => 840, 'w' => 420, 'h' => 84, 'color' => '#25d366', 'radius' => 42],
                    $t('cta', 'Button text', 'Reply YES to order', ['x' => 60, 'y' => 864, 'w' => 420, 'size' => 30, 'color' => '#053b2b', 'font' => 'Poppins', 'align' => 'center', 'lines' => 1]),
                ],
            ]],
            'whatsapp-status-deal' => ['whatsapp_template', 'WhatsApp Status — today\'s deal', 'Vertical image for WhatsApp Status.', ['whatsapp', 'status', 'deal'], [
                'width' => 1080, 'height' => 1920,
                'background' => ['type' => 'gradient', 'from' => '#064e3b', 'to' => '#10b981'],
                'photo' => ['x' => 90, 'y' => 640, 'w' => 900, 'h' => 760, 'radius' => 40],
                'layers' => [
                    $t('eyebrow', 'Label', "TODAY'S DEAL", ['x' => 90, 'y' => 260, 'w' => 900, 'size' => 44, 'color' => '#a7f3d0', 'font' => 'Montserrat', 'align' => 'center', 'lines' => 1]),
                    $t('headline', 'Deal', 'Fresh Mangoes ₹499 / dozen', ['x' => 90, 'y' => 340, 'w' => 900, 'size' => 84, 'color' => '#ffffff', 'font' => 'Poppins', 'align' => 'center', 'lines' => 3]),
                    $t('cta', 'Call to action', 'Message us to book yours', ['x' => 90, 'y' => 1500, 'w' => 900, 'size' => 48, 'weight' => 600, 'color' => '#ffffff', 'font' => 'Poppins', 'align' => 'center', 'lines' => 2]),
                    $t('brand', 'Business name', 'Your Business', ['x' => 90, 'y' => 1720, 'w' => 900, 'size' => 36, 'weight' => 400, 'color' => '#d1fae5', 'font' => 'Inter', 'align' => 'center', 'lines' => 1]),
                ],
            ]],
            'whatsapp-thank-you' => ['whatsapp_template', 'Thank-you / order update card', 'Square card to thank customers or share an order update.', ['whatsapp', 'thank you', 'order'], [
                'width' => 1080, 'height' => 1080,
                'background' => ['type' => 'color', 'color' => '#ffffff'],
                'layers' => [
                    ['type' => 'circle', 'cx' => 540, 'cy' => 330, 'r' => 130, 'color' => '#dcfce7'],
                    ['type' => 'circle', 'cx' => 540, 'cy' => 330, 'r' => 86, 'color' => '#25d366'],
                    $t('headline', 'Headline', 'Thank you for your order!', ['x' => 90, 'y' => 520, 'w' => 900, 'size' => 64, 'color' => '#111827', 'font' => 'Poppins', 'align' => 'center', 'lines' => 2]),
                    $t('details', 'Details', 'We are packing it now and will share tracking details here on WhatsApp.', ['x' => 120, 'y' => 720, 'w' => 840, 'size' => 34, 'weight' => 400, 'color' => '#4b5563', 'font' => 'Inter', 'align' => 'center', 'lines' => 3]),
                    $t('brand', 'Business name', 'Your Business', ['x' => 90, 'y' => 940, 'w' => 900, 'size' => 32, 'weight' => 600, 'color' => '#059669', 'font' => 'Inter', 'align' => 'center', 'lines' => 1]),
                ],
            ]],
        ];
    }
}
