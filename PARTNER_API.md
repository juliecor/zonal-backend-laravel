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

## PHP integration example (filipinohomes backend)

```php
$ch = curl_init('https://apizonal.leuteriorealty.com/api/partner/zonal-summary?'
    . http_build_query(['province' => 'CEBU', 'city' => 'CEBU CITY', 'barangay' => 'LAHUG']));
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_HTTPHEADER => ['X-API-Key: ' . getenv('ZONAL_PARTNER_KEY'), 'Accept: application/json'],
    CURLOPT_TIMEOUT => 10,
]);
$summary = json_decode(curl_exec($ch), true);
```

## Errors

| Status | Meaning                                  |
|--------|------------------------------------------|
| 401    | Missing `X-API-Key` header               |
| 403    | Key not in `PARTNER_API_KEYS`            |
| 400    | Missing required param (e.g. `province`) |
| 429    | Over 240 requests/min — back off         |
