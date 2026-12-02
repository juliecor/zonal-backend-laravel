# Zonal Values — Partner API

Server-to-server API for the company's other websites (filipinohomes.com,
rent.ph, leuteriorealty.com) to read BIR zonal values **without** user login or
token charging. The public app/website endpoints are untouched.

Base URL: `https://apizonal.leuteriorealty.com/api`

## Authentication

Every `/partner/*` request needs the key in a header:

```
X-API-Key: <your key>
```

Keys are set on the server in `.env` as `PARTNER_API_KEYS` (comma-separated —
issue **one key per site** so a leaked key can be rotated without breaking the
others):

```
PARTNER_API_KEYS=zvp_live_fh_xxx,zvp_live_rent_yyy
```

⚠️ **Call only from the partner site's backend.** A key placed in browser
JavaScript is public. If filipinohomes needs the data client-side, add a small
proxy route on the filipinohomes server that holds the key.

Requests are throttled at 240/min per IP. Responses are cacheable (rows 1h,
summaries 1h, computed server-side every 12h) — please cache on your side too.

## 1. `GET /partner/zonal-summary` — per-barangay stats (recommended)

The one-call answer for a listing page: *"BIR zonal values in this barangay
range from ₱X to ₱Y (median ₱Z)."*

| Param      | Required | Example           |
|------------|----------|-------------------|
| `province` | ✅       | `CEBU`            |
| `city`     | ✅       | `CEBU CITY`       |
| `barangay` | optional | `LAHUG`           |

```
GET /api/partner/zonal-summary?province=CEBU&city=CEBU%20CITY&barangay=LAHUG
```

```json
{
  "ok": true,
  "province": "CEBU",
  "city": "CEBU CITY",
  "count": 4213,
  "city_stats": { "min": 400, "max": 250000, "median": 9500 },
  "barangays": [
    {
      "barangay": "LAHUG",
      "count": 148,
      "min": 3500,
      "max": 165000,
      "median": 25000,
      "classifications": ["RR", "CR", "C-1"]
    }
  ]
}
```

Omit `barangay` to get every barangay of the city in one response (good for a
city directory page). Values are ₱ per square meter.

## 2. `GET /partner/zonal-values` — street-level rows

| Param                 | Required | Notes                                   |
|-----------------------|----------|-----------------------------------------|
| `province`            | ✅       | exact DB name, e.g. `CEBU`, `NCR`       |
| `city`                | optional | exact DB name, e.g. `CEBU CITY`         |
| `barangay`            | optional | exact DB name                           |
| `classification_code` | optional | e.g. `RR`, `CR`                         |
| `q`                   | optional | LIKE search on street/vicinity/barangay |
| `sort`                | optional | `value_desc` or `value_asc`             |
| `page` / `per_page`   | optional | per_page 1–100, default 50              |

```
GET /api/partner/zonal-values?province=CEBU&city=CEBU%20CITY&barangay=LAHUG&per_page=50
```

Response is a standard Laravel paginator: `data[]` rows
(`province, city_municipality, barangay, street_location, vicinity,
classification_code, value_per_sqm`) plus `current_page, last_page, total,
per_page`.

## 3. Place name lists (no key needed — already public)

Use these to build dropdowns / match your own location names to ours:

```
GET /api/facets/city-province-index        → every (province, city) pair
GET /api/facets/cities?province=CEBU       → cities of a province
GET /api/facets/barangays?province=CEBU&city=CEBU%20CITY
GET /api/facets/classifications?province=CEBU
```

Names are the exact DB strings — pass them back verbatim to the endpoints
above (they match exactly, e.g. `CEBU CITY` not `Cebu`).

---

# Integration guide — step by step

Everything below is for the developer wiring this into a partner site
(e.g. filipinohomes.com). You need only two things from the zonalvalue team:

1. **This document**
2. **Your API key** (looks like `zvp_live_fh_…`) — sent to you separately

No account, no OAuth, no IP whitelist — the key in a header is the whole setup.

## Step 1 — store the key on your SERVER

Put the key in your site's server environment, e.g. in your `.env`:

```
ZONAL_PARTNER_KEY=zvp_live_fh_...(the key you received)...
```

🚫 **Never** put the key in browser JavaScript, a mobile app, or anything the
public can "view source" on. Anyone holding the key can read the whole
database. All calls must happen from your backend (see Step 4 if your page
needs the data client-side).

## Step 2 — make your first call

Quick test from a terminal (replace the key):

```bash
curl -H "X-API-Key: zvp_live_fh_..." \
  "https://apizonal.leuteriorealty.com/api/partner/zonal-summary?province=CEBU&city=CEBU%20CITY&barangay=LAHUG"
```

You should get JSON with min / median / max ₱-per-sqm for that barangay.

**PHP (plain cURL):**

```php
function zonalSummary(string $province, string $city, string $barangay = ''): ?array
{
    $qs = http_build_query(array_filter([
        'province' => $province, 'city' => $city, 'barangay' => $barangay,
    ]));
    $ch = curl_init("https://apizonal.leuteriorealty.com/api/partner/zonal-summary?$qs");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_HTTPHEADER => ['X-API-Key: ' . getenv('ZONAL_PARTNER_KEY'), 'Accept: application/json'],
        CURLOPT_TIMEOUT => 10,
    ]);
    $res = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return $code === 200 ? json_decode($res, true) : null;
}

$s = zonalSummary('CEBU', 'CEBU CITY', 'LAHUG');
// $s['barangays'][0] => ['barangay'=>'LAHUG','min'=>24000,'max'=>200000,'median'=>56000,...]
```

**Laravel:**

```php
$s = Http::withHeaders(['X-API-Key' => config('services.zonal.key')])
    ->timeout(10)
    ->get('https://apizonal.leuteriorealty.com/api/partner/zonal-summary', [
        'province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => 'LAHUG',
    ])->json();
```

**Node / Next.js (server-side only — API route, server component, etc.):**

```js
const res = await fetch(
  "https://apizonal.leuteriorealty.com/api/partner/zonal-summary?" +
    new URLSearchParams({ province: "CEBU", city: "CEBU CITY", barangay: "LAHUG" }),
  { headers: { "X-API-Key": process.env.ZONAL_PARTNER_KEY } }
);
const summary = await res.json();
```

## Step 3 — match YOUR place names to OURS (important!)

The API matches names **exactly** as they appear in the BIR database:
`CEBU CITY` works, `Cebu` or `Cebu City,` does not. Your listings probably
store locations differently, so build a one-time mapping using the free
public endpoints (no key needed):

```
GET https://apizonal.leuteriorealty.com/api/facets/city-province-index
    → every { province, city } pair in the database (the master list)

GET https://apizonal.leuteriorealty.com/api/facets/barangays?province=CEBU&city=CEBU%20CITY
    → exact barangay names of one city
```

Practical recipe: uppercase your own city/barangay name, strip punctuation,
then find the DB name that equals it or starts with it ("LAHUG" → "LAHUG",
"PASIG" → "PASIG CITY"). Cache the mapping — these lists rarely change.

If a lookup returns `"count": 0`, it's almost always a name mismatch, not
missing data — check the facets list for the exact spelling.

## Step 4 — if the browser needs the data: proxy it

Don't call us from the browser (that exposes the key). Add a tiny route on
YOUR server that forwards the request:

```php
// e.g. https://filipinohomes.com/api/zonal?city=CEBU%20CITY&barangay=LAHUG
// (plain PHP sketch — adapt to your framework/router)
$summary = zonalSummary('CEBU', $_GET['city'] ?? '', $_GET['barangay'] ?? '');
header('Content-Type: application/json');
header('Cache-Control: public, max-age=3600');
echo json_encode($summary);
```

Your frontend calls your own `/api/zonal` route; the key never leaves your
server.

## Step 5 — cache on your side

BIR zonal values change rarely (our side already caches summaries for 12h).
Please cache responses for **at least 1 hour** (a day is fine) keyed by
province+city+barangay. This keeps you far away from the 240 req/min
throttle even on busy pages — with caching, a whole city's listings cost
one API call per day.

## Step 6 — show it

Suggested display for a listing page, using the `summary` response:

> **BIR Zonal Value — Lahug, Cebu City**
> ₱24,000 – ₱200,000 per sqm (median ₱56,000)
> _Source: zonalvalue.ph · BIR zonal values are for tax purposes and may
> differ from market prices._

(`min`/`max`/`median` come straight from `barangays[0]`; the disclaimer
wording keeps expectations right — zonal ≠ market value.)

## Troubleshooting

| Symptom                          | Cause → fix                                                          |
|----------------------------------|----------------------------------------------------------------------|
| `401 Missing X-API-Key header`   | Header not sent — check the header name is exactly `X-API-Key`        |
| `403 Invalid API key`            | Key typo/truncated, or not yet added on the zonal server              |
| `400 province is required`       | `province` param missing (`zonal-summary` also requires `city`)       |
| `429 Too Many Requests`          | Over 240/min from one IP — add caching (Step 5), retry after a minute |
| `200` but `"count": 0`           | Place name doesn't match the DB spelling — see Step 3                 |
| Timeout on first city call       | Big city being computed+cached (up to ~10s once per 12h) — retry once |

Questions / new keys / key rotation: contact the zonalvalue.ph team
(Julie / juliecor).
