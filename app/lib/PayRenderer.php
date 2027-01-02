<?php
// SPDX-License-Identifier: Apache-2.0
declare(strict_types=1);

namespace Onitok\Pay;

/**
 * Auth-gated HTML renderer for the dedicated Payment Portal (pay.onitok.com).
 */
final class PayRenderer
{
    public static function h(string $v): string
    {
        return htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    public static function money(int $minor, string $currency): string
    {
        return number_format($minor / 100, 2, ',', ' ') . ' ' . $currency;
    }

    public static function renderLoginGate(string $sessionId = ''): string
    {
        $loginUrl = '/api.php?op=auth/login' . ($sessionId !== '' ? '&session=' . rawurlencode($sessionId) : '');
        $note = $sessionId !== ''
            ? 'Zaloguj się przez PersonAuth kontem użytym przy składaniu zamówienia, aby otworzyć bezpieczny checkout.'
            : 'Portal płatności jest dostępny wyłącznie dla zalogowanych użytkowników PersonAuth (OTP e-mail + PKCE).';
        return self::shell(
            'Onitok Pay — Wymagane logowanie',
            <<<HTML
    <div class="card" style="max-width:580px;margin:20px auto;">
      <div class="pill">PersonAuth Required &bull; HTTP 401 &bull; Tylko dla zalogowanych</div>
      <h1>Logowanie do bramki płatności</h1>
      <p class="sub">{$note}</p>
      <div class="actions">
        <a class="btn btn-primary" href="{$loginUrl}">Zaloguj się przez PersonAuth (OTP e-mail) &rarr;</a>
        <a class="btn btn-ghost" href="https://user.onitok.com/">Panel klienta (user.onitok.com)</a>
      </div>
    </div>
HTML
        );
    }

    public static function renderOverview(array $cfg, array $statuses, array $actor, array $mySessions, string $csrf, string $cspNonce = ''): string
    {
        $nonceAttr = $cspNonce !== '' ? ' nonce="' . self::h($cspNonce) . '"' : '';
        $rows = '';
        foreach ($statuses as $st) {
            $badgeCls = $st['enabled']
                ? ($st['mode'] === 'live' ? 'badge ok' : ($st['mode'] === 'sandbox' ? 'badge warn' : 'badge info'))
                : 'badge muted';
            $badgeTxt = $st['enabled']
                ? ($st['mode'] === 'live' ? 'LIVE GOTOWY' : ($st['mode'] === 'sandbox' ? 'SANDBOX TEST' : 'B2B / PROFORMA'))
                : 'NIE SKONFIGUROWANO';
            $rows .= '<tr>'
                . '<td><strong>' . self::h((string)$st['label']) . '</strong></td>'
                . '<td><span class="' . $badgeCls . '">' . self::h($badgeTxt) . '</span></td>'
                . '<td>' . self::h((string)$st['description']) . '</td>'
                . '</tr>';
        }
        $sessRows = '';
        foreach ($mySessions as $s) {
            $sid = self::h((string)$s['id']);
            $pname = self::h((string)$s['plan_name']);
            $gross = self::h(self::money((int)$s['gross_minor'], (string)$s['currency']));
            $st = self::h((string)$s['status']);
            $sessRows .= "<tr><td class=\"mono\">{$sid}</td><td>{$pname}</td><td>{$gross}</td><td><span class=\"badge info\">{$st}</span></td><td><a class=\"btn btn-ghost\" style=\"padding:5px 10px;font-size:0.82rem;\" href=\"/?session={$sid}\">Otwórz</a></td></tr>";
        }
        if ($sessRows === '') {
            $sessRows = '<tr><td colspan="5" style="color:var(--muted);">Brak sesji płatności dla tego konta. Wybierz pakiet na <a href="https://user.onitok.com/">user.onitok.com</a>.</td></tr>';
        }
        $email = self::h((string)$actor['email']);
        $routerUrl = self::h((string)($cfg['router']['api_url'] ?? 'https://api.prototypowanie.pl'));
        $plPreview = PayRouterClient::localGeoFallback('PL', 'payment', 'PLN');
        $euPreview = PayRouterClient::localGeoFallback('DE', 'subscription', 'EUR', 'DE123456789');
        $plOrder = self::h(implode(' → ', (array)$plPreview['provider_order']));
        $euOrder = self::h(implode(' → ', (array)$euPreview['provider_order']));

        return self::shell(
            'Onitok Pay — Portal płatności B2B & Checkout',
            <<<HTML
    <div class="hero-box">
      <div class="pill">Zalogowany: {$email} &bull; Geo-Router: {$routerUrl}</div>
      <h1>Twoje płatności w <span class="acc">Onitok Pay</span></h1>
      <p class="lead">Kanał płatności dostępny wyłącznie dla zalogowanych użytkowników. Zlecenia przekazywane są do centralnego API <span class="mono">{$routerUrl}</span> (geo-routing dostawców wg lokalizacji).</p>
      <div class="actions">
        <a class="btn btn-primary" href="https://user.onitok.com/">Nowe zamówienie w user.onitok.com &rarr;</a>
        <a class="btn btn-ghost" href="/api.php?op=openapi">OpenAPI 3.1</a>
        <button id="logoutBtn" class="btn btn-ghost" type="button">Wyloguj</button>
      </div>
    </div>

    <div class="card" style="margin-bottom:20px;">
      <h2>Moje sesje płatności</h2>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Sesja</th><th>Pakiet</th><th>Kwota brutto</th><th>Status</th><th>Akcja</th></tr></thead>
          <tbody>{$sessRows}</tbody>
        </table>
      </div>
    </div>

    <div class="card">
      <h2>Geo-Routing operatorów i status bramek</h2>
      <p class="sub">PL (prototypowanie.pl, 23% VAT): <span class="mono">{$plOrder}</span> &bull; EU (VAT-UE 0%): <span class="mono">{$euOrder}</span></p>
      <div class="table-wrap">
        <table>
          <thead><tr><th>Kanał płatności</th><th>Status</th><th>Opis</th></tr></thead>
          <tbody>{$rows}</tbody>
        </table>
      </div>
    </div>
    <script{$nonceAttr}>
      document.getElementById('logoutBtn')?.addEventListener('click', async function () {
        await fetch('/api.php?op=auth/logout', { method: 'POST', headers: { 'X-Onitok-Pay': '1', 'X-CSRF': '{$csrf}' } });
        window.location.href = '/';
      });
    </script>
HTML
        );
    }

    public static function renderCheckout(array $cfg, array $session, array $statuses, string $csrf, ?array $actor = null, string $cspNonce = ''): string
    {
        $nonceAttr = $cspNonce !== '' ? ' nonce="' . self::h($cspNonce) . '"' : '';
        $sid = self::h((string)$session['id']);
        $extOrder = self::h((string)$session['external_order_id']);
        $planName = self::h((string)$session['plan_name']);
        $tenant = self::h((string)$session['tenant_slug']);
        $buyerName = self::h((string)$session['buyer_name']);
        $buyerEmail = self::h((string)$session['buyer_email']);
        $buyerNip = self::h((string)$session['buyer_nip']);
        $buyerCountry = self::h((string)$session['buyer_country']);
        $currency = (string)$session['currency'];
        $netStr = self::h(self::money((int)$session['amount_minor'], $currency));
        $vatStr = self::h(self::money((int)$session['vat_minor'], $currency));
        $grossStr = self::h(self::money((int)$session['gross_minor'], $currency));
        $status = (string)$session['status'];
        $returnUrl = self::h((string)$session['return_url']);
        $cancelUrl = self::h((string)$session['cancel_url']);
        $bankCfg = $cfg['providers']['bank_transfer'] ?? [];
        $iban = trim((string)($bankCfg['iban'] ?? ''));
        $bankName = trim((string)($bankCfg['bank_name'] ?? ''));
        $recipient = trim((string)($bankCfg['recipient'] ?? (string)$cfg['seller']['name']));
        $geo = json_decode((string)($session['geo_route_json'] ?? '{}'), true);
        if (!is_array($geo) || empty($geo['region'])) {
            $geo = PayRouterClient::localGeoFallback($buyerCountry ?: 'PL', (string)($session['mode'] ?? 'payment'), $currency, $buyerNip);
        }
        $geoSummary = self::h(($geo['region'] ?? 'PL') . ' • ' . ($geo['billing_entity']['legal_name'] ?? 'prototypowanie.pl') . ' • ' . implode(' → ', (array)($geo['provider_order'] ?? [])));

        if ($status === 'paid') {
            $isLive = ((int)$session['is_live']) === 1;
            $modeNote = $isLive
                ? '<span class="badge ok">PŁATNOŚĆ POTWIERDZONA (LIVE)</span>'
                : '<span class="badge warn">PŁATNOŚĆ TESTOWA (SANDBOX — BEZ OBCIĄŻENIA)</span>';
            $ref = self::h((string)$session['payment_reference']);
            $sha = self::h((string)$session['receipt_sha256']);
            $paidAt = self::h((string)$session['paid_at']);
            $body = <<<HTML
    <div class="card">
      {$modeNote}
      <h1 style="margin-top:12px;">Zamówienie opłacone: {$planName}</h1>
      <p class="sub">Zamówienie <span class="mono">{$extOrder}</span> &bull; Referencja <span class="mono">{$ref}</span> &bull; Data <span class="mono">{$paidAt}</span></p>
      <div class="summary-grid">
        <div><span>Nabywca</span><strong>{$buyerName}</strong></div>
        <div><span>Kwota brutto</span><strong>{$grossStr}</strong></div>
        <div><span>Geo-Routing</span><strong class="mono">{$geoSummary}</strong></div>
        <div><span>Skrót potwierdzenia SHA-256</span><strong class="mono">{$sha}</strong></div>
      </div>
      <div class="actions" style="margin-top:24px;">
        <a class="btn btn-primary" href="{$returnUrl}">Wróć do Panelu Klienta i odbierz licencję &rarr;</a>
      </div>
    </div>
HTML;
            return self::shell('Potwierdzenie płatności — Onitok Pay', $body);
        }

        $transferBanner = '';
        if ($status === 'awaiting_transfer') {
            $ref = self::h((string)$session['payment_reference']);
            $ibanHtml = $iban !== '' ? '<span class="mono">' . self::h($iban) . '</span>' : '<em>Numer IBAN zostanie potwierdzony na fakturze proforma e-mailem</em>';
            $bankNameHtml = $bankName !== '' ? ' (' . self::h($bankName) . ')' : '';
            $transferBanner = <<<HTML
    <div class="notice info">
      <strong>Zarejestrowano płatność B2B / Proforma</strong> &bull; Tytuł przelewu: <span class="mono">{$ref}</span><br>
      Odbiorca: <strong>{$recipient}</strong>{$bankNameHtml}<br>
      Rachunek IBAN: {$ibanHtml} &bull; Kwota: <strong>{$grossStr}</strong>
      <div style="margin-top:12px;"><a class="btn btn-ghost" href="{$returnUrl}">Wróć do Moich zamówień &rarr;</a></div>
    </div>
HTML;
        }

        $methodsHtml = '';
        foreach ($statuses as $st) {
            $id = (string)$st['id'];
            $label = self::h((string)$st['label']);
            $desc = self::h((string)$st['description']);
            if (!$st['enabled']) {
                $methodsHtml .= <<<HTML
          <label class="method disabled">
            <input type="radio" name="provider" value="{$id}" disabled>
            <div>
              <strong>{$label}</strong>
              <span class="badge muted">NIE SKONFIGUROWANO</span>
              <p>{$desc}</p>
            </div>
          </label>
HTML;
                continue;
            }
            $checked = $id === 'bank_transfer' ? ' checked' : '';
            $tag = $st['mode'] === 'sandbox'
                ? '<span class="badge warn">SANDBOX TEST</span>'
                : ($st['mode'] === 'live' ? '<span class="badge ok">LIVE</span>' : '<span class="badge info">B2B PROFORMA</span>');
            $methodsHtml .= <<<HTML
          <label class="method">
            <input type="radio" name="provider" value="{$id}"{$checked}>
            <div>
              <strong>{$label}</strong> {$tag}
              <p>{$desc}</p>
            </div>
          </label>
HTML;
        }

        $tenantRow = $tenant !== '' ? '<div><span>Docelowy tenant</span><strong class="mono">' . $tenant . '</strong></div>' : '';
        $nipRow = $buyerNip !== '' ? '<div><span>NIP</span><strong class="mono">' . $buyerNip . '</strong></div>' : '';

        $body = <<<HTML
    {$transferBanner}
    <div class="grid-2">
      <div class="card">
        <div class="pill">Sesja płatności <span class="mono">{$sid}</span></div>
        <h1>Podsumowanie zamówienia</h1>
        <div class="summary-grid">
          <div><span>Pakiet</span><strong>{$planName}</strong></div>
          <div><span>Numer zamówienia</span><strong class="mono">{$extOrder}</strong></div>
          {$tenantRow}
          <div><span>Nabywca</span><strong>{$buyerName}</strong></div>
          <div><span>E-mail</span><strong>{$buyerEmail}</strong></div>
          {$nipRow}
          <div><span>Kraj rozliczeniowy</span><strong>{$buyerCountry}</strong></div>
          <div><span>Geo-Router (api.prototypowanie.pl)</span><strong class="mono">{$geoSummary}</strong></div>
          <div><span>Kwota netto</span><strong>{$netStr}</strong></div>
          <div><span>VAT</span><strong>{$vatStr}</strong></div>
          <div class="total"><span>Do zapłaty brutto</span><strong>{$grossStr}</strong></div>
        </div>
        <p class="sub" style="margin-top:16px;"><a href="{$cancelUrl}">Anuluj i wróć do user.onitok.com</a></p>
      </div>

      <div class="card">
        <h2>Wybierz metodę płatności</h2>
        <form id="payForm" method="post" action="/api.php?op=checkout/start">
          <input type="hidden" name="_csrf" value="{$csrf}">
          <input type="hidden" name="session_id" value="{$sid}">
          <div class="methods">
            {$methodsHtml}
          </div>
          <div class="consents">
            <label><input type="checkbox" name="consent_terms" value="1" required> Akceptuję <a href="https://onitok.com/legal/terms.html" target="_blank" rel="noopener">Regulamin (B2B/SLA)</a> oraz <a href="https://onitok.com/legal/privacy.html" target="_blank" rel="noopener">Politykę prywatności</a>.</label>
            <label><input type="checkbox" name="consent_digital" value="1" required> Wyrażam zgodę na natychmiastowe dostarczenie poświadczenia i instrukcji wdrożenia po zaksięgowaniu płatności.</label>
          </div>
          <div id="payMsg" class="notice" style="display:none;"></div>
          <div class="actions" style="margin-top:18px;">
            <button type="submit" class="btn btn-primary" id="submitBtn">Zamawiam z obowiązkiem zapłaty</button>
          </div>
        </form>
      </div>
    </div>
    <script{$nonceAttr}>
      (function () {
        var form = document.getElementById('payForm');
        var msg = document.getElementById('payMsg');
        var btn = document.getElementById('submitBtn');
        if (!form) return;
        form.addEventListener('submit', async function (ev) {
          ev.preventDefault();
          msg.style.display = 'none';
          btn.disabled = true;
          var fd = new FormData(form);
          var provider = fd.get('provider');
          var payload = {
            session_id: fd.get('session_id'),
            provider: provider,
            consent_terms: !!fd.get('consent_terms'),
            consent_digital: !!fd.get('consent_digital')
          };
          var endpoint = provider === 'sandbox' ? '/api.php?op=checkout/sandbox-complete' : '/api.php?op=checkout/start';
          try {
            var res = await fetch(endpoint, {
              method: 'POST',
              headers: {
                'Content-Type': 'application/json',
                'X-Onitok-Pay': '1',
                'X-CSRF': fd.get('_csrf')
              },
              body: JSON.stringify(payload)
            });
            var data = await res.json();
            if (!res.ok || !data.ok) {
              throw new Error(data.error || ('Błąd HTTP ' + res.status));
            }
            if (data.redirect_url) {
              window.location.href = data.redirect_url;
              return;
            }
            if (data.return_url && provider === 'sandbox') {
              window.location.href = data.return_url;
              return;
            }
            window.location.reload();
          } catch (e) {
            msg.className = 'notice err';
            msg.textContent = e.message;
            msg.style.display = 'block';
            btn.disabled = false;
          }
        });
      })();
    </script>
HTML;

        return self::shell('Finalizacja płatności — Onitok Pay', $body);
    }

    private static function shell(string $title, string $body): string
    {
        $safeTitle = self::h($title);
        return <<<HTML
<!doctype html>
<html lang="pl">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{$safeTitle}</title>
  <style>
    :root { --bg:#0B1020; --card:#121932; --border:#25335c; --text:#E2E8F0; --muted:#94A3B8; --acc:#38BDF8; --ok:#34D399; --warn:#FBBF24; --err:#F87171; }
    * { box-sizing:border-box; margin:0; padding:0; }
    body { font-family:-apple-system,BlinkMacSystemFont,"Segoe UI",Roboto,Inter,sans-serif; background:radial-gradient(1100px 550px at 50% -10%, #192652 0%, var(--bg) 60%); color:var(--text); line-height:1.55; min-height:100vh; }
    a { color:var(--acc); text-decoration:none; } a:hover { text-decoration:underline; }
    header { background:#0f162d; border-bottom:1px solid var(--border); padding:14px 0; }
    .wrap { max-width:1100px; margin:0 auto; padding:0 22px; }
    .nav { display:flex; align-items:center; justify-content:space-between; gap:16px; }
    .brand { display:flex; align-items:center; gap:10px; font-weight:800; font-size:1.15rem; color:var(--text); }
    .dot { width:11px; height:11px; border-radius:50%; background:linear-gradient(135deg, var(--acc), var(--ok)); }
    .nav-links { display:flex; gap:18px; font-size:0.9rem; } .nav-links a { color:var(--muted); }
    main { padding:34px 0 60px; }
    .hero-box { margin-bottom:26px; }
    .pill { display:inline-block; padding:4px 12px; border-radius:999px; border:1px solid var(--border); color:var(--acc); font-size:0.8rem; font-weight:600; margin-bottom:12px; }
    h1 { font-size:clamp(1.6rem, 3.2vw, 2.3rem); line-height:1.18; margin-bottom:10px; }
    h2 { font-size:1.25rem; margin-bottom:10px; }
    .acc { color:var(--acc); }
    .lead, .sub { color:var(--muted); font-size:0.95rem; margin-bottom:16px; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:14px; padding:24px; }
    .grid-2 { display:grid; grid-template-columns:1fr 1.15fr; gap:22px; }
    @media (max-width:860px) { .grid-2 { grid-template-columns:1fr; } }
    .actions { display:flex; flex-wrap:wrap; gap:12px; }
    .btn { display:inline-flex; align-items:center; justify-content:center; padding:11px 18px; border-radius:10px; font-weight:600; font-size:0.93rem; border:1px solid transparent; cursor:pointer; }
    .btn-primary { background:linear-gradient(135deg, var(--acc), #2563eb); color:#fff; }
    .btn-ghost { background:#0e152b; color:var(--text); border-color:var(--border); }
    .mono { font-family:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace; font-size:0.84rem; word-break:break-all; }
    .table-wrap { overflow-x:auto; border:1px solid var(--border); border-radius:10px; }
    table { width:100%; border-collapse:collapse; font-size:0.9rem; }
    th, td { text-align:left; padding:12px 14px; border-bottom:1px solid var(--border); }
    th { color:var(--muted); font-size:0.78rem; text-transform:uppercase; }
    tr:last-child td { border-bottom:none; }
    .badge { display:inline-block; padding:2px 8px; border-radius:999px; font-size:0.72rem; font-weight:700; margin-left:6px; }
    .badge.ok { background:rgba(52,211,153,.15); color:var(--ok); border:1px solid rgba(52,211,153,.4); }
    .badge.warn { background:rgba(251,191,36,.15); color:var(--warn); border:1px solid rgba(251,191,36,.4); }
    .badge.info { background:rgba(56,189,248,.15); color:var(--acc); border:1px solid rgba(56,189,248,.4); }
    .badge.muted { background:rgba(148,163,184,.12); color:var(--muted); border:1px solid rgba(148,163,184,.3); }
    .summary-grid { display:grid; gap:10px; margin-top:12px; }
    .summary-grid > div { display:flex; justify-content:space-between; gap:12px; padding:8px 0; border-bottom:1px dashed var(--border); font-size:0.92rem; }
    .summary-grid > div span { color:var(--muted); }
    .summary-grid > div.total { border-bottom:none; font-size:1.08rem; padding-top:12px; }
    .methods { display:grid; gap:10px; margin-bottom:16px; }
    .method { display:flex; gap:12px; align-items:flex-start; padding:12px 14px; border:1px solid var(--border); border-radius:10px; background:#0d1429; cursor:pointer; }
    .method.disabled { opacity:.55; cursor:not-allowed; }
    .method input { margin-top:4px; }
    .method p { color:var(--muted); font-size:0.84rem; margin-top:2px; }
    .consents { display:grid; gap:8px; font-size:0.86rem; color:var(--muted); margin-bottom:14px; }
    .consents label { display:flex; gap:8px; align-items:flex-start; }
    .notice { padding:14px 16px; border-radius:10px; margin-bottom:16px; border:1px solid var(--border); font-size:0.9rem; }
    .notice.info { background:rgba(56,189,248,.1); border-color:rgba(56,189,248,.45); }
    .notice.err { background:rgba(248,113,113,.12); border-color:rgba(248,113,113,.45); color:#fecaca; }
    footer.onitok-portal-footer { border-top:1px solid var(--border); padding:24px 0 36px; color:var(--muted); font-size:0.84rem; margin-top:24px; }
    .onitok-foot-head { display:flex; flex-wrap:wrap; justify-content:space-between; gap:10px 16px; padding-bottom:12px; border-bottom:1px solid var(--border); margin-bottom:14px; }
    .onitok-foot-grid { display:grid; grid-template-columns:repeat(auto-fit, minmax(190px, 1fr)); gap:14px 22px; }
    .onitok-foot-group { display:flex; flex-direction:column; gap:5px; }
    .onitok-foot-group strong { color:var(--text); font-size:0.78rem; text-transform:uppercase; letter-spacing:0.05em; margin-bottom:2px; }
    .onitok-foot-group a, .onitok-foot-head a { color:var(--muted); text-decoration:none; }
    .onitok-foot-group a:hover, .onitok-foot-head a:hover { color:var(--acc); text-decoration:underline; }
  </style>
</head>
<body>
  <header>
    <div class="wrap nav">
      <a class="brand" href="/"><span class="dot"></span><span>onitok <small style="color:var(--acc);font-weight:600;">pay</small></span></a>
      <nav class="nav-links">
        <a href="https://onitok.com/">Oferta</a>
        <a href="https://user.onitok.com/">Panel klienta</a>
        <a href="https://docs.onitok.com/">Dokumentacja</a>
      </nav>
    </div>
  </header>
  <main><div class="wrap">{$body}</div></main>
  <footer class="onitok-portal-footer">
    <div class="wrap">
      <div class="onitok-foot-head">
        <div><strong>pay.onitok.com</strong> &bull; Portal płatności B2B (tylko dla zalogowanych)</div>
        <div><a href="https://personauth.com/" target="_blank" rel="noopener">PersonAuth SSO</a> &bull; <a href="mailto:info@prototypowanie.pl">info@prototypowanie.pl</a></div>
      </div>
      <div class="onitok-foot-grid">
        <div class="onitok-foot-group">
          <strong>Portale onitok.com</strong>
          <a href="https://onitok.com/">onitok.com</a>
          <a href="https://admin.onitok.com/">admin.onitok.com</a>
          <a href="https://user.onitok.com/">user.onitok.com</a>
          <a href="https://pay.onitok.com/">pay.onitok.com</a>
          <a href="https://get.onitok.com/">get.onitok.com</a>
          <a href="https://docs.onitok.com/" target="_blank" rel="noopener">docs.onitok.com</a>
          <a href="https://status.onitok.com/">status.onitok.com</a>
        </div>
        <div class="onitok-foot-group">
          <strong>Ekosystem onitok.net</strong>
          <a href="https://onitok.net/">onitok.net</a>
          <a href="https://nano.onitok.net/">nano.onitok.net</a>
          <a href="https://pi.onitok.net/">pi.onitok.net</a>
          <a href="https://orin.onitok.net/">orin.onitok.net</a>
          <a href="https://get.onitok.net/">get.onitok.net</a>
          <a href="https://docs.onitok.net/">docs.onitok.net</a>
          <a href="https://nas.onitok.net/">nas.onitok.net</a>
          <a href="https://status.onitok.net/">status.onitok.net</a>
        </div>
        <div class="onitok-foot-group">
          <strong>Infrastruktura i tożsamość</strong>
          <a href="https://personauth.com/" target="_blank" rel="noopener">PersonAuth SSO</a>
          <a href="https://personauth.com/api/v1/portal/menu" target="_blank" rel="noopener">Katalog portali PersonAuth</a>
          <a href="https://status.personauth.com/" target="_blank" rel="noopener">PersonAuth Status</a>
          <a href="https://github.com/semcod/portalhub" target="_blank" rel="noopener">PortalHub</a>
          <a href="https://github.com/semcod/portalmenu" target="_blank" rel="noopener">PortalMenu</a>
        </div>
        <div class="onitok-foot-group">
          <strong>Prawne i kontakt</strong>
          <a href="https://onitok.com/legal/terms.html">Regulamin</a>
          <a href="https://onitok.com/legal/privacy.html">RODO</a>
          <a href="https://onitok.com/legal/dpa.html">DPA</a>
          <a href="https://onitok.com/legal/sla.html">SLA</a>
          <a href="mailto:info@prototypowanie.pl">info@prototypowanie.pl</a>
        </div>
      </div>
    </div>
  </footer>
  <script src="https://cdn.jsdelivr.net/gh/semcod/portalmenu@9edbccfa3a311e5256540c6ff184ab5e3ac38edd/portalmenu.js" data-portalmenu data-title="PortalHub • PersonAuth" defer></script>
</body>
</html>
HTML;
    }
}
