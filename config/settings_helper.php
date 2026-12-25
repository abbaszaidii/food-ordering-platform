<?php
// config/settings_helper.php — Load & cache store settings
// Usage: require_once 'config/settings_helper.php'; then call settings()

function settings(): array {
    static $cache = null;
    if ($cache !== null) return $cache;

    $defaults = [
        'store_name'        => 'FoodFlow',
        'store_description' => 'Fresh food, fast delivery.',
        'shop_open_time'    => '11:00',
        'shop_close_time'   => '23:00',
        'shop_days_closed'  => '',
        'primary_color'     => '#E8450A',
        'secondary_color'   => '#1A4FA0',
        'accent_color'      => '#D4920A',
        'font_primary'      => 'DM Sans',
        'font_secondary'    => 'Poppins',
        'banner_1' => '', 'banner_2' => '', 'banner_3' => '', 'banner_4' => '', 'banner_5' => '',
        'store_logo' => '',
        'store_province'  => 'Punjab',
        'tax_enabled'     => '0',
        'tax_number'      => '',
        'tip_enabled'     => '0',
        'shop_address'      => '',
        'whatsapp_number'   => '',
        'social_facebook'   => '', 'social_instagram' => '', 'social_tiktok' => '',
        'social_twitter'    => '', 'social_youtube'   => '',
        'fb_pixel_id'              => '',
        'fb_conversion_api_token'  => '',
        'fb_domain_verification'   => '',
        'google_analytics_id'      => '',
        'topbar_bg_color'   => '#FFFFFF',
        'cats_nav_bg_color' => '#FFFFFF',
        'footer_bg_color'   => '#1C1A17',
        'nav_text_color'    => '#5C5750',
        'nav_hover_color'   => '#E8450A',
        'bank_name' => '', 'bank_account_title' => '', 'bank_account_number' => '', 'bank_iban' => '',
        'jazzcash_merchant_id' => '', 'jazzcash_password' => '', 'jazzcash_integrity_salt' => '',
        'stripe_publishable_key' => '', 'stripe_secret_key' => '',
        'loyalty_enabled' => '1',
        'loyalty_redemption_rate' => '1',
        'store_province'    => 'Punjab',
        'tax_enabled'       => '0',
        'tax_number'        => '',
        'tip_enabled'       => '0',
        'cash_tolerance'    => '50',   // Rs a cash-up may be over or short and still count as OK
        'cashup_overdue_hours' => '16', // an open shift older than this is flagged
    ];

    try {
        $rows = db()->query('SELECT setting_key, setting_value FROM settings')->fetchAll();
        foreach ($rows as $r) {
            $defaults[$r['setting_key']] = $r['setting_value'];
        }
    } catch (Exception $e) {
        // settings table doesn't exist yet — return defaults
    }

    $cache = $defaults;
    return $cache;
}

// ── Check if shop is currently closed ─────────────────────
// ── Pakistan province tax rates (restaurant/food service) ──
function getProvinceTaxRates(): array {
    // Each province has:
    // 'rate_cash'   — rate for cash
    // 'rate_online' — rate for bank transfer, JazzCash and card
    // Punjab & ICT: 5% online, standard cash rate
    // Sindh, KPK, Balochistan: 8% online, standard cash rate
    return [
        'Punjab'          => ['rate_cash' => 16, 'rate_online' => 5,  'name' => 'Punjab GST',      'authority' => 'PRA'],
        'Sindh'           => ['rate_cash' => 15, 'rate_online' => 8,  'name' => 'Sindh SST',       'authority' => 'SRB'],
        'KPK'             => ['rate_cash' => 15, 'rate_online' => 8,  'name' => 'KPK GST',         'authority' => 'KPRA'],
        'Balochistan'     => ['rate_cash' => 15, 'rate_online' => 8,  'name' => 'Balochistan GST', 'authority' => 'BRA'],
        'Islamabad (ICT)' => ['rate_cash' => 16, 'rate_online' => 5,  'name' => 'Federal GST',     'authority' => 'FBR'],
        'AJK'             => ['rate_cash' => 13, 'rate_online' => 13, 'name' => 'AJK GST',         'authority' => 'AJKRA'],
        'Gilgit-Baltistan'=> ['rate_cash' => 0,  'rate_online' => 0,  'name' => 'No Sales Tax',    'authority' => ''],
    ];
}

// $paymentMethod: 'cod' = cash rate; 'bank_transfer'|'jazzcash'|'stripe' = online rate
function getTaxRate(string $paymentMethod = 'cod'): array {
    $s        = settings();
    $province = $s['store_province'] ?? 'Punjab';
    $rates    = getProvinceTaxRates();
    $info     = $rates[$province] ?? ['rate_cash' => 0, 'rate_online' => 0, 'name' => 'No Tax', 'authority' => ''];

    $isOnline = in_array($paymentMethod, ['jazzcash', 'stripe', 'bank_transfer']);
    $rate     = $isOnline ? $info['rate_online'] : $info['rate_cash'];

    return [
        'rate'      => $rate,
        'name'      => $info['name'],
        'authority' => $info['authority'],
        'rate_cash' => $info['rate_cash'],
        'rate_online'=> $info['rate_online'],
    ];
}

function isTaxEnabled(): bool {
    $s = settings();
    return ($s['tax_enabled'] ?? '0') === '1';
}

function isTipEnabled(): bool {
    $s = settings();
    return ($s['tip_enabled'] ?? '0') === '1';
}

// ── Is the loyalty program enabled? ────────────────────────
function loyaltyEnabled(): bool {
    $s = settings();
    return ($s['loyalty_enabled'] ?? '1') === '1';
}

// The owner's one-click switch: website orders (delivery, pickup, pre-orders) paused. Orders taken in person
// (till, waiters, salesmen, QR at a table) carry on.
function webOrdersPaused(): bool {
    return (settings()['web_orders_paused'] ?? '0') === '1';
}

// Delivery switched off: the website offers pickup (and dine-in) only
function deliveryPaused(): bool {
    return (settings()['delivery_paused'] ?? '0') === '1';
}

// Dine-in switched off for customers: no Dine in choice on the website and no ordering from a table's QR card.
// Staff can still seat guests and take table orders at the till or on the waiter phone.
function dineInPaused(): bool {
    return (settings()['dinein_paused'] ?? '0') === '1';
}

// One setting read straight from the table (settings() is cached for the whole request)
function freshSetting(string $key, string $default): string {
    $s = db()->prepare('SELECT setting_value FROM settings WHERE setting_key = ?');
    $s->execute([$key]);
    $v = $s->fetchColumn();
    return $v === false || $v === null ? $default : (string)$v;
}

// Table bookings switched off: the website shows no booking form. Staff can still add bookings. New sites start off.
function bookingsPaused(): bool {
    return freshSetting('bookings_paused', '1') === '1';
}

// Customers can book a table on the website: bookings on, and customer dine-in not paused
function websiteBookingsOpen(): bool {
    return !bookingsPaused() && freshSetting('dinein_paused', '0') !== '1';
}

// The ways a customer can order on the website right now
function websiteOrderTypes(): array {
    return array_values(array_filter(['delivery', 'pickup', 'dine_in'], fn($t) => !($t === 'delivery' && deliveryPaused()) && !($t === 'dine_in' && dineInPaused())));
}

function shopStatus(): array {
    $s   = settings();
    $now = new DateTime('now');
    $today = $now->format('Y-m-d');
    $time  = $now->format('H:i');
    $dow   = (int)$now->format('w'); // 0=Sun..6=Sat

    // Check holiday table
    try {
        $h = db()->prepare('SELECT * FROM store_holidays WHERE date = ?');
        $h->execute([$today]);
        $holiday = $h->fetch();
        if ($holiday) {
            if ($holiday['all_day']) {
                return ['open' => false, 'reason' => 'holiday', 'message' => $holiday['reason'] ?: 'Closed for a holiday today'];
            } else {
                // Check if current time within holiday closure window
                if ($holiday['start_time'] && $holiday['end_time']) {
                    if ($time >= $holiday['start_time'] && $time <= $holiday['end_time']) {
                        return ['open' => false, 'reason' => 'holiday', 'message' => $holiday['reason'] ?: 'Temporarily closed today'];
                    }
                }
            }
        }
    } catch (Exception $e) {}

    // Check weekly closed days
    $closedDays = array_filter(array_map('trim', explode(',', $s['shop_days_closed'] ?? '')));
    if (in_array((string)$dow, $closedDays)) {
        $dayNames = ['Sunday','Monday','Tuesday','Wednesday','Thursday','Friday','Saturday'];
        return ['open' => false, 'reason' => 'weekly', 'message' => 'Closed on ' . $dayNames[$dow] . 's'];
    }

    // Check daily hours
    $open  = $s['shop_open_time']  ?? '00:00';
    $close = $s['shop_close_time'] ?? '23:59';

    if ($open <= $close) {
        // Normal same-day range
        if ($time < $open || $time > $close) {
            return ['open' => false, 'reason' => 'hours', 'message' => "We're open daily from $open to $close"];
        }
    } else {
        // Overnight range (e.g. 18:00 - 02:00)
        if ($time > $close && $time < $open) {
            return ['open' => false, 'reason' => 'hours', 'message' => "We're open daily from $open to $close"];
        }
    }

    return ['open' => true, 'reason' => null, 'message' => null];
}

// ── Output dynamic CSS variables based on settings ─────────
function settingsCSS(): string {
    $s = settings();
    $primary   = htmlspecialchars($s['primary_color']   ?: '#E8450A');
    $secondary = htmlspecialchars($s['secondary_color'] ?: '#1A4FA0');
    $accent    = htmlspecialchars($s['accent_color']    ?: '#D4920A');
    $fontP     = htmlspecialchars($s['font_primary']    ?: 'DM Sans');
    $fontS     = htmlspecialchars($s['font_secondary']  ?: 'Poppins');
    $topbar    = htmlspecialchars($s['topbar_bg_color']   ?: '#FFFFFF');
    $catsNav   = htmlspecialchars($s['cats_nav_bg_color'] ?: '#FFFFFF');
    $footerBg  = htmlspecialchars($s['footer_bg_color']   ?: '#1C1A17');
    $navText   = htmlspecialchars($s['nav_text_color']    ?: '#5C5750');
    $navHover  = htmlspecialchars($s['nav_hover_color']   ?: $primary);

    return "
    <style>
      :root {
        --primary: $primary;
        --pd: $primary;
        --blue: $secondary;
        --gold: $accent;
        --font-primary: '$fontP', sans-serif;
        --font-secondary: '$fontS', sans-serif;
        --topbar-bg: $topbar;
        --catsnav-bg: $catsNav;
        --footer-bg: $footerBg;
        --nav-text: $navText;
        --nav-hover: $navHover;
      }
      body { font-family: var(--font-primary); }
      h1,h2,h3,.mtitle,.lpts,.fn { font-family: var(--font-secondary); }
      .navbar { background: var(--topbar-bg); }
      .cats-wrap, .cats { background: var(--catsnav-bg); }
      .site-footer { background: var(--footer-bg); }
      .nl, .cc, .nav-links a { color: var(--nav-text); }
      .nl:hover, .nl.active, .cc:hover, .cc.active { color: var(--nav-hover); }
      .cc.active { border-color: var(--nav-hover); background: color-mix(in srgb, var(--nav-hover) 12%, transparent); }
    </style>
    <link href=\"https://fonts.googleapis.com/css2?family=" . urlencode($fontP) . ":wght@400;500;600;700&family=" . urlencode($fontS) . ":wght@600;700;800&display=swap\" rel=\"stylesheet\">
    ";
}

// ── Output marketing pixel scripts ─────────────────────────
function marketingScripts(): string {
    $s = settings();
    $out = '';

    // Google Analytics
    if (!empty($s['google_analytics_id'])) {
        $gaId = htmlspecialchars($s['google_analytics_id']);
        $out .= "
        <script async src=\"https://www.googletagmanager.com/gtag/js?id=$gaId\"></script>
        <script>
          window.dataLayer = window.dataLayer || [];
          function gtag(){dataLayer.push(arguments);}
          gtag('js', new Date());
          gtag('config', '$gaId');
        </script>";
    }

    // Facebook Pixel
    if (!empty($s['fb_pixel_id'])) {
        $pixelId = htmlspecialchars($s['fb_pixel_id']);
        $out .= "
        <script>
          !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
          n.callMethod.apply(n,arguments):n.queue.push(arguments)};
          if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
          n.queue=[];t=b.createElement(e);t.async=!0;
          t.src=v;s=b.getElementsByTagName(e)[0];
          s.parentNode.insertBefore(t,s)}(window, document,'script',
          'https://connect.facebook.net/en_US/fbevents.js');
          fbq('init', '$pixelId');
          fbq('track', 'PageView');
        </script>
        <noscript><img height=\"1\" width=\"1\" style=\"display:none\" src=\"https://www.facebook.com/tr?id=$pixelId&ev=PageView&noscript=1\"/></noscript>";
    }

    // Domain verification meta tag
    if (!empty($s['fb_domain_verification'])) {
        $verify = htmlspecialchars($s['fb_domain_verification']);
        $out .= "\n<meta name=\"facebook-domain-verification\" content=\"$verify\" />";
    }

    return $out;
}

// ── Render footer with contact, socials, WhatsApp ─────────
// ── Render store logo (image if uploaded, else emoji icon) ─
function renderLogo(string $basePath = '', string $size = '32px'): string {
    $s = settings();
    $logo = $s['store_logo'] ?? '';
    if (!empty($logo)) {
        $src = $basePath . htmlspecialchars($logo);
        // Use height-based sizing with auto width so wide/rectangular logos aren't cropped
        return "<img src=\"$src\" alt=\"Logo\" style=\"height:$size;width:auto;max-width:160px;border-radius:6px;object-fit:contain;flex-shrink:0\">";
    }
    return "<div class=\"nav-logo-icon\" style=\"width:$size;height:$size\">🍽</div>";
}

function renderFooter(string $basePath = ''): string {
    $s = settings();
    $whatsapp = preg_replace('/[^0-9]/', '', $s['whatsapp_number'] ?? '');

    $socials = [
        'facebook'  => ['🔵', 'Facebook',  $s['social_facebook']  ?? ''],
        'instagram' => ['📷', 'Instagram', $s['social_instagram'] ?? ''],
        'tiktok'    => ['🎵', 'TikTok',    $s['social_tiktok']    ?? ''],
        'twitter'   => ['🐦', 'Twitter/X', $s['social_twitter']   ?? ''],
        'youtube'   => ['▶️', 'YouTube',   $s['social_youtube']   ?? ''],
    ];

    $socialLinks = '';
    foreach ($socials as $key => [$icon, $label, $url]) {
        if (!empty($url)) {
            $socialLinks .= '<a href="'.htmlspecialchars($url).'" target="_blank" rel="noopener" class="footer-social">'.$icon.' '.$label.'</a>';
        }
    }

    $html = '<footer class="site-footer">
      <div class="footer-grid">
        <div>
          <div class="footer-logo">'.renderLogo($basePath, '36px').' <span>'.htmlspecialchars($s['store_name'] ?: 'FoodFlow').'</span></div>
          <p class="footer-desc">'.htmlspecialchars($s['store_description'] ?: '').'</p>
        </div>
        <div>
          <div class="footer-heading">📍 Location</div>
          <p class="footer-text">'.htmlspecialchars($s['shop_address'] ?: 'Address not set').'</p>
        </div>
        <div>
          <div class="footer-heading">📱 Contact</div>';
    if ($whatsapp) {
        $html .= '<p class="footer-text">WhatsApp: <a href="https://wa.me/'.$whatsapp.'" target="_blank" style="color:#25D366;font-weight:600">'.htmlspecialchars($s['whatsapp_number']).'</a></p>';
    }
    $html .= '</div>
        <div>
          <div class="footer-heading">🔗 Follow Us</div>
          <div class="footer-socials">'.($socialLinks ?: '<span class="footer-text">No social links set</span>').'</div>
        </div>
      </div>
      <div class="footer-bottom">© '.date('Y').' '.htmlspecialchars($s['store_name'] ?: 'FoodFlow').'. All rights reserved.</div>
    </footer>';

    // WhatsApp floating chat icon
    if ($whatsapp) {
        $html .= '<a href="https://wa.me/'.$whatsapp.'" target="_blank" class="whatsapp-fab" title="Chat with us on WhatsApp">
          <svg viewBox="0 0 32 32" width="28" height="28" fill="#fff"><path d="M16.001 3C9.373 3 4 8.373 4 15.001c0 2.652.866 5.105 2.334 7.094L4.999 28l5.997-1.305C12.91 27.546 14.421 28 16.001 28 22.629 28 28 22.628 28 15.999S22.629 3 16.001 3zm0 22.5c-1.474 0-2.892-.404-4.13-1.165l-.296-.179-3.557.774.756-3.464-.193-.314A9.456 9.456 0 0 1 6.5 15.001 9.5 9.5 0 1 1 16.001 25.5zm5.221-7.099c-.286-.143-1.69-.834-1.951-.929-.262-.096-.452-.143-.643.143-.19.286-.737.929-.904 1.119-.166.19-.333.214-.619.071-.286-.143-1.207-.445-2.299-1.42-.85-.758-1.424-1.694-1.591-1.98-.166-.286-.018-.44.125-.583.128-.128.286-.333.429-.5.143-.166.19-.286.286-.476.095-.19.048-.357-.024-.5-.071-.143-.643-1.55-.881-2.124-.232-.558-.468-.482-.643-.491-.166-.008-.357-.01-.548-.01-.19 0-.5.071-.762.357-.262.286-1 1-.998 2.41.002 1.41.987 2.77.99 2.964l.022.357c-.002.013-.05 1.66.954 2.643.524.514 1.024 1.005 1.024 1.005s2.36 1.27 4.45 2.13c1.71.71 2.97.79 3.96.51.7-.2 1.43-.65 1.63-1.28.2-.63.2-1.18.14-1.28-.06-.1-.25-.16-.53-.3z"/></svg>
        </a>';
    }

    return $html;
}

// ── Render closed-shop banner ──────────────────────────────
function renderClosedBanner(): string {
    $status = shopStatus();
    if ($status['open']) return '';

    return '<div class="closed-banner">
      🔒 <b>We\'re currently closed</b> — '.htmlspecialchars($status['message']).'. You can browse the menu but ordering is disabled.
    </div>';
}

// ── Render a small live open/closed status pill for navbar ─
function renderLiveStatus(): string {
    $status = shopStatus();
    if ($status['open']) {
        return '<span class="live-status live-status-open" title="We are currently accepting orders">🟢 Open</span>';
    }
    $msg = htmlspecialchars($status['message'] ?? 'Closed');
    return '<span class="live-status live-status-closed" title="'.$msg.'">🔴 Closed</span>';
}

// ── Pre-Order helpers ─────────────────────────────────────
function isPreOrderEnabled(): bool {
    $s = settings();
    return ($s['preorder_enabled'] ?? '0') === '1';
}

function isHolidayClosed(string $date): bool {
    try {
        $h = db()->prepare('SELECT 1 FROM store_holidays WHERE date = ? AND all_day = 1');
        $h->execute([$date]);
        return (bool)$h->fetchColumn();
    } catch (Exception $e) { return false; }
}

function getNextOpeningSlots(int $intervalMins = 30): array {
    if ($intervalMins < 5) $intervalMins = 30;
    $s = settings();
    $openTime   = $s['shop_open_time']  ?? '11:00';
    $closeTime  = $s['shop_close_time'] ?? '23:00';
    $closedDays = array_filter(explode(',', $s['shop_days_closed'] ?? ''), 'strlen');
    $now        = time();
    $slots      = [];

    // Detect overnight hours (e.g. opens 15:00, closes 07:55 next day)
    $openH  = (int)explode(':', $openTime)[0]  * 60 + (int)explode(':', $openTime)[1];
    $closeH = (int)explode(':', $closeTime)[0] * 60 + (int)explode(':', $closeTime)[1];
    $overnight = $closeH < $openH; // true = closes next calendar day

    // Search up to 3 days ahead
    for ($dayOffset = 0; $dayOffset <= 3; $dayOffset++) {
        $checkDay     = $now + ($dayOffset * 86400);
        $dayOfWeek    = (int)date('w', $checkDay);
        $checkDateStr = date('Y-m-d', $checkDay);

        if (in_array((string)$dayOfWeek, $closedDays) || isHolidayClosed($checkDateStr)) continue;

        $openTs = strtotime($checkDateStr . ' ' . $openTime);

        if ($overnight) {
            // Closes next calendar day
            $nextDateStr = date('Y-m-d', $checkDay + 86400);
            $closeTs     = strtotime($nextDateStr . ' ' . $closeTime);
        } else {
            $closeTs = strtotime($checkDateStr . ' ' . $closeTime);
        }

        // Only consider future opening times
        if ($openTs <= $now && !($overnight && $now < $closeTs)) {
            // Opening already passed today — skip to next day
            continue;
        }

        // If overnight and we're currently within the closing window (e.g. 00:00-07:55)
        // use today's close time directly
        if ($overnight && $now < $closeTs && $openTs > $now) {
            // We are before today's opening — use today's open time
        }

        // Slot start = max of opening time and (now + 15 mins)
        $slotStart = max($openTs, $now + 900);
        // Round up to next interval
        $slotStart = (int)ceil($slotStart / ($intervalMins * 60)) * ($intervalMins * 60);

        $label = $dayOffset === 0 ? 'Today' : ($dayOffset === 1 ? 'Tomorrow' : date('l', $checkDay));

        while ($slotStart < $closeTs && count($slots) < 20) {
            $slots[] = [
                'value' => date('Y-m-d H:i:s', $slotStart),
                'label' => $label . ' ' . date('g:i A', $slotStart),
                'day'   => $label,
                'time'  => date('g:i A', $slotStart),
                'ts'    => $slotStart,
            ];
            $slotStart += $intervalMins * 60;
        }

        if (!empty($slots)) break;
    }

    return $slots;
}

function getNextOpeningLabel(): string {
    $s = settings();
    $openTime   = $s['shop_open_time']  ?? '11:00';
    $closedDays = array_filter(explode(',', $s['shop_days_closed'] ?? ''), 'strlen');
    $now        = time();

    for ($dayOffset = 0; $dayOffset <= 7; $dayOffset++) {
        $checkDay  = $now + ($dayOffset * 86400);
        $dayOfWeek = (int)date('w', $checkDay);
        if (in_array((string)$dayOfWeek, $closedDays)) continue;
        $openTs = strtotime(date('Y-m-d', $checkDay) . ' ' . $openTime);
        if ($openTs > $now) {
            $label = $dayOffset === 0 ? 'Today' : ($dayOffset === 1 ? 'Tomorrow' : date('l', $checkDay));
            return $label . ' at ' . date('g:i A', $openTs);
        }
    }
    return 'soon';
}


require_once __DIR__ . '/site_state.php';
