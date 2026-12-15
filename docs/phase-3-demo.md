# Phase 3 demo: buildings, machinery and businesses

A 30-minute walk-through for the Assessor's office and the business permit office (plan Day 70),
showing Weeks 11-13 on the LGU's own data. Run it on staging, never on live data.

## Before the demo

- [ ] Staging is up with a copy of the LGU's parcels, and its barangay outlines.
- [ ] Accounts: one Encoder, one Assessor, one System Admin (signed in in separate browsers).
- [ ] A few photos of real buildings, taken with a phone's location turned on.
- [ ] A spreadsheet of 5-10 machines from a real FAAS (or the template, filled in).
- [ ] The BPLS's latest export, or 20 rows of it with the PIN column filled where known.
- [ ] The parcel for each step chosen in advance, with its PIN written down.

## 1. Buildings (Encoder, 8 min)

1. Tax Map → zoom to the chosen parcel → **Buildings** tab → **Add building**: *Main house*, Residential, 2 floors, 180 m², built 1998, concrete, good.
2. **Draw footprint**: trace the roof on the satellite image; corners snap to the parcel's edge. Save.
3. Draw a second one deliberately past the parcel's edge: the yellow warning appears.
4. **Photos → Add photos**: upload the phone photos. Point out *Processing…*, the blue GPS dot, **Show where taken**.
5. Tick the **Buildings** and **Photos** layers; click a building to come back to it.

## 2. Machinery (Assessor, 7 min)

1. A commercial parcel → **Machinery** tab → **Add machine**: a generator, acquired and first operated dates, acquisition, freight and installation costs.
2. Open it: the year-by-year depreciation table, 5% a year down to 20% (RA 7160 sec. 225).
3. Parcels → **Import machinery** → the prepared spreadsheet. Show a wrong PIN being caught, fix it, import.
4. Mention LGU Settings → Tax rates for a slower rate or higher minimum, within the Code's limits.

## 3. Businesses (Encoder and System Admin, 10 min)

1. Parcels → **Import businesses** → the BPLS export. Read the summary: new, updated, on a parcel, parcel not found.
2. Import it. Tick the **Businesses** layer: dots by category; click one.
3. On a parcel with an unmatched business: **Businesses → Link from the BPLS**, search, **On this parcel**.
4. Import the same file again: everything *unchanged*, nothing doubled.
5. System Admin: LGU Settings → **Integrations** → make a key. Hand over `docs/integrations/bpls.md`; show the `curl` dry run from it.

## 4. Splits keep everything together (Tax Mapper, 3 min)

Split the parcel from step 1 between its two buildings: buildings, machinery and businesses move to the new parcel they stand on.

## Questions to ask the room

- Does the BPLS have a permanent business ID, separate from the yearly permit number? (Needed for updates.)
- Can the BPLS fill in the PIN, or record GPS positions during inspections?
- Who will run the BPLS side of the integration, and on which server?
- Which machinery types and building kinds are missing from the lists?
- Are photo sizes (up to 20 MB, scaled to 2560 px) right for field inspections?

## After the demo

Write down what broke, what was confusing and what was asked for, in the issue tracker, before the end of the day.
