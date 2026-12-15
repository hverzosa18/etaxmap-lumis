# BPLS integration contract

How an LGU's Business Permit and Licensing System (BPLS) sends its businesses to eTaxMap LUMIS
(plan Day 69). The BPLS calls eTaxMap; eTaxMap never calls the BPLS.

Version 1 · December 2026

## In short

1. The LGU's System Admin makes a key in **LGU Settings → Integrations** and gives it to the BPLS team.
2. The BPLS sends its businesses, up to 1,000 per request, to `POST /api/integrations/bpls/businesses`.
3. eTaxMap matches each business to its parcel by PIN, or else by GPS position, and adds it or updates the one it already has with the same `bpls_id`.
4. Send whenever businesses change (a new permit, a renewal, a closure), or send everything nightly. Sending the same data again changes nothing.

## Authentication

Every request carries the key as a bearer token:

```
Authorization: Bearer 12|kD8s…
Accept: application/json
Content-Type: application/json
```

- A key works for this endpoint only. Any other eTaxMap address answers `403`.
- A key belongs to one LGU. Businesses always go to that LGU.
- Keys expire (90 days to 2 years, chosen when made) and can be revoked at any time. A revoked or expired key gets `401`. Ask the System Admin for a new one.
- Keep the key secret, like a password: on the server, never in a browser or a mobile app.

## The request

`POST /api/integrations/bpls/businesses`

```json
{
  "dry_run": false,
  "businesses": [
    {
      "bpls_id": "BIN-2026-00123",
      "name": "Greenhills Bakery",
      "owner_name": "Ana Reyes",
      "tin": "123-456-789-000",
      "line_of_business": "Bakery",
      "kind": "food",
      "address": "12 Ortigas Ave, Greenhills",
      "permit_no": "MP-2026-0456",
      "permit_year": 2026,
      "permit_status": "active",
      "employees": 8,
      "capital": 500000,
      "gross_sales": 1250000.5,
      "registered_on": "2019-03-04",
      "remarks": null,
      "pin": "116-02-021-01-020",
      "lat": 14.60012,
      "lng": 121.05031
    }
  ]
}
```

| Field | Required | Type | Notes |
|---|---|---|---|
| `bpls_id` | yes | text, ≤ 60 | The BPLS's own permanent ID for the business (account or business ID number). eTaxMap uses it to recognise the business next time. Do not send a permit number that changes every year here. |
| `name` | yes | text, ≤ 200 | Business or trade name |
| `owner_name` | | text, ≤ 200 | Owner, proprietor or corporation |
| `tin` | | text, ≤ 20 | Digits and dashes only |
| `line_of_business` | | text, ≤ 200 | As written in the BPLS |
| `kind` | | code | `retail`, `wholesale`, `food`, `services`, `manufacturing`, `financial`, `real_estate`, `other`. Default `other`. |
| `address` | | text, ≤ 300 | |
| `permit_no` | | text, ≤ 60 | This year's Mayor's permit number |
| `permit_year` | | integer | 1950 to next year |
| `permit_status` | | code | `active`, `expired`, `closed`. Default `active`. Closed businesses stay on record but leave the map. |
| `employees` | | integer | 0 or more |
| `capital`, `gross_sales` | | number | Pesos, 0 or more, up to 2 decimals |
| `registered_on` | | date | `YYYY-MM-DD`, not in the future |
| `remarks` | | text, ≤ 1000 | |
| `pin` | | text | The parcel's Property Index Number, with or without dashes. Must be an active parcel of the LGU. |
| `lat`, `lng` | | number | WGS 84 decimal degrees, both or neither, inside the Philippines |

- At most 1,000 businesses per request; send more in several requests.
- Each `bpls_id` at most once per request.
- **A field sent as `null` clears what eTaxMap has; a field left out keeps it.** Send `null` for what the BPLS no longer has (a TIN removed), and leave out what it never tracks.
- `dry_run: true` checks everything and reports what would happen, saving nothing. Use it while building the integration.

### How the parcel is found

1. **`pin`**, when sent, must be an active parcel; otherwise the record is an error.
2. Else **`lat`/`lng`**: the parcel the point falls in.
3. Else, for a business eTaxMap already has on a parcel (linked earlier, or by an assessor by hand), that parcel stays.
4. Else the business is saved without a parcel. Assessors link it from a parcel's **Businesses** tab. A business linked by hand stays where the assessor put it until the BPLS sends a PIN or position for it.

GPS positions are also used to show the business on the map; without one, the map shows it in the middle of its building or parcel.

## The response

`200 OK` when every record is right:

```json
{
  "data": {
    "received": 2,
    "created": 1,
    "updated": 1,
    "unchanged": 0,
    "saved": true,
    "on_parcels": 2,
    "not_on_parcels": 0,
    "errors": [],
    "more_errors": 0
  }
}
```

`saved` is `false` for a dry run. `unchanged` counts records identical to what eTaxMap already has.

`422 Unprocessable Content` when any record is wrong. **Nothing in the request is saved**; fix the records and send the request again:

```json
{
  "data": {
    "received": 2,
    "saved": false,
    "errors": [
      { "index": 1, "field": "lat", "message": "The latitude is not in the Philippines." },
      { "index": 1, "field": "bpls_id", "message": "The bpls id field is required." }
    ],
    "more_errors": 0
  }
}
```

`index` is the record's position in `businesses`, counting from 0. At most 200 errors are listed; `more_errors` says how many more there are.

A request that is wrong as a whole (no `businesses`, more than 1,000) answers `422` with a `message` and `errors` keyed by field, Laravel's usual form.

## Other answers

| Status | Meaning | What to do |
|---|---|---|
| `401` | No key, or the key is revoked or expired | Ask the System Admin for a new key |
| `403` | The key is not a BPLS key, or its System Admin no longer has that role, or the address is not the BPLS endpoint | Check the address and the key |
| `429` | More than 60 requests a minute | Wait for the `Retry-After` seconds, then send again |
| `5xx` | eTaxMap had a problem | Send the same request again later; it is safe to repeat |

## Testing

1. Ask for a key on the LGU's test (staging) eTaxMap first.
2. Send a few businesses with `"dry_run": true` and check the counts and errors.
3. Send them for real, then look them up on the Tax Map (**Businesses** layer) and in a parcel's **Businesses** tab.
4. Send the same request again: every record should be `unchanged`.

```bash
curl -sS https://staging.example.gov.ph/api/integrations/bpls/businesses \
  -H "Authorization: Bearer $BPLS_KEY" -H "Accept: application/json" -H "Content-Type: application/json" \
  -d '{"dry_run": true, "businesses": [{"bpls_id": "TEST-1", "name": "Test Store", "pin": "116-02-021-01-020"}]}'
```

## Without an integration

An LGU whose BPLS cannot call eTaxMap exports a spreadsheet instead and imports it on the **Parcels** page with **Import businesses**: the same fields as columns, checked and matched the same way (see the user guide).
