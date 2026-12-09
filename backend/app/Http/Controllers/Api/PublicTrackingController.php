<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\WebsiteForm;
use App\Services\Tracking\TrackingService;
use App\Services\Tracking\WebsiteFormService;
use App\Support\Tenancy\CurrentTenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Validator;

/**
 * Public (बिना login) — customer की website / YouTube दर्शक के लिए:
 *
 *  GET  /api/public/t/{code}            → tracking link click → redirect (UTM + ytc)
 *  POST /api/public/forms/{key}         → website form → Lead (JSON या साधारण HTML form)
 *  GET  /api/public/forms/{key}/embed.js → website पर लगाने वाला छोटा script (UTM / ytc याद रखकर form भेजता है)
 *
 * हर request tenant context (runAs) में; form की domain list + rate limit + honeypot से spam रोक।
 */
class PublicTrackingController extends Controller
{
    public function redirect(string $code, Request $request, TrackingService $tracking): RedirectResponse|Response
    {
        $url = $tracking->click($code, $request);

        return $url
            ? redirect()->away($url, 302)->header('Cache-Control', 'no-store')->header('Referrer-Policy', 'no-referrer-when-downgrade')
            : response('This link is not available.', 404)->header('Content-Type', 'text/plain');
    }

    public function submit(string $key, Request $request, WebsiteFormService $forms, CurrentTenant $current): JsonResponse|RedirectResponse
    {
        $form = WebsiteForm::withoutTenantScope()->with('tenant')->where('public_key', $key)->where('is_active', true)->first();
        abort_if(! $form || ! $form->tenant, 404, 'This form is not available.');

        $host = parse_url((string) ($request->headers->get('origin') ?: $request->headers->get('referer')), PHP_URL_HOST);
        if (! $form->allowsHost($host)) {
            return response()->json(['message' => 'This form cannot be submitted from this website.'], 403);
        }

        // Honeypot: इंसान को दिखता नहीं, bots भर देते हैं → चुपचाप "success"
        if (filled($request->input('_hp')) || filled($request->input('website'))) {
            return $this->done($request, $form);
        }

        $validator = Validator::make($request->all(), [
            'name' => ['nullable', 'string', 'max:150'],
            'phone' => ['nullable', 'string', 'max:30', 'regex:/^[+\d\s\-().]{6,30}$/', 'required_without:email'],
            'email' => ['nullable', 'email:rfc', 'max:191', 'required_without:phone'],
            'company' => ['nullable', 'string', 'max:150'],
            'message' => ['nullable', 'string', 'max:5000'],
            'utm_source' => ['nullable', 'string', 'max:150'],
            'utm_medium' => ['nullable', 'string', 'max:150'],
            'utm_campaign' => ['nullable', 'string', 'max:150'],
            'utm_content' => ['nullable', 'string', 'max:150'],
            'utm_term' => ['nullable', 'string', 'max:150'],
            'ytc' => ['nullable', 'string', 'size:26'],
            'page_url' => ['nullable', 'string', 'max:2000'],
        ], [
            'phone.required_without' => 'Please enter your phone number or email.',
            'email.required_without' => 'Please enter your phone number or email.',
            'phone.regex' => 'Please enter a valid phone number.',
        ]);

        if ($validator->fails()) {
            return $request->expectsJson() || $request->isJson()
                ? response()->json(['message' => $validator->errors()->first(), 'errors' => $validator->errors()], 422)
                : redirect()->away($this->back($request, $form, ['form_error' => $validator->errors()->first()]));
        }

        $current->runAs($form->tenant, fn () => $forms->submit($form, $validator->validated()));

        return $this->done($request, $form);
    }

    /** Website पर: <script src=".../embed.js" async></script> + <form data-crm-form="{key}"> */
    public function embed(string $key): Response
    {
        $form = WebsiteForm::withoutTenantScope()->where('public_key', $key)->first();
        abort_if(! $form, 404);

        $endpoint = json_encode($form->submitUrl());
        $keyJson = json_encode($form->public_key);

        $js = <<<JS
/* CRM website form — UTM / YouTube click id याद रखकर form भेजता है। कोई third-party cookie नहीं। */
(function () {
  var ENDPOINT = {$endpoint}, KEY = {$keyJson}, STORE = 'crm_attribution';
  var PARAMS = ['utm_source', 'utm_medium', 'utm_campaign', 'utm_content', 'utm_term', 'ytc'];
  var saved = {};
  try {
    var q = new URLSearchParams(location.search), fresh = {}, got = false;
    PARAMS.forEach(function (p) { var v = q.get(p); if (v) { fresh[p] = v.slice(0, 150); got = true; } });
    if (got) { fresh._t = Date.now(); localStorage.setItem(STORE, JSON.stringify(fresh)); }
    saved = JSON.parse(localStorage.getItem(STORE) || '{}');
    if (!saved._t || Date.now() - saved._t > 30 * 864e5) { saved = {}; localStorage.removeItem(STORE); }
  } catch (e) { saved = {}; }

  function bind(form) {
    form.addEventListener('submit', function (ev) {
      ev.preventDefault();
      var data = {};
      new FormData(form).forEach(function (v, k) { data[k] = v; });
      PARAMS.forEach(function (p) { if (!data[p] && saved[p]) data[p] = saved[p]; });
      data.page_url = location.href.split('#')[0];
      var btn = form.querySelector('[type=submit]'), out = form.querySelector('[data-crm-message]');
      if (btn) btn.disabled = true;
      fetch(ENDPOINT, { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(data) })
        .then(function (r) { return r.json().then(function (j) { return { ok: r.ok, j: j }; }); })
        .then(function (res) {
          var text = res.j.message || (res.ok ? 'Thank you! We will contact you soon.' : 'Please check your details.');
          if (out) { out.textContent = text; } else { alert(text); }
          if (res.ok) form.reset();
        })
        .catch(function () { if (out) out.textContent = 'Could not send. Please try again.'; })
        .then(function () { if (btn) btn.disabled = false; });
    });
  }
  function init() { document.querySelectorAll('form[data-crm-form="' + KEY + '"]').forEach(bind); }
  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init); else init();
})();
JS;

        return response($js, 200)
            ->header('Content-Type', 'application/javascript; charset=utf-8')
            ->header('Cache-Control', 'public, max-age=3600');
    }

    private function done(Request $request, WebsiteForm $form): JsonResponse|RedirectResponse
    {
        return $request->expectsJson() || $request->isJson()
            ? response()->json(['message' => 'Thank you! We will contact you soon.'], 201)
            : redirect()->away($form->redirect_url ?: $this->back($request, $form, ['submitted' => 1]));
    }

    private function back(Request $request, WebsiteForm $form, array $query): string
    {
        $base = (string) ($request->headers->get('referer') ?: $form->redirect_url ?: config('app.url'));
        if (! preg_match('#^https?://#i', $base)) {
            $base = (string) config('app.url');
        }

        return $base.(str_contains($base, '?') ? '&' : '?').http_build_query($query);
    }
}
