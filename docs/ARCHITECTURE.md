# atfm-tools — Architecture

**Status**: Design lock for v0.3
**Last updated**: 2026-04-11
**Owner**: skyelaird

This document is the authoritative description of what atfm-tools is, what it
does, and how its pieces fit together. If something in this document contradicts
code, the document is right and the code is wrong — update the code, not the doc.

For per-term definitions (EOBT vs TOBT vs TSAT vs TTOT vs CTOT, EDCT vs CTOT,
TMI vs flow measure vs restriction, etc.), see [GLOSSARY.md](GLOSSARY.md).

For the operational-SME view of the design (ELDT/TLDT/CTOT model, freeze
horizon rationale, CTOT scope, slot allocation flow) see
[DESIGN.md](DESIGN.md). This document is the engineering counterpart —
same model, more plumbing.

---

## 1. Purpose

atfm-tools is a lightweight, independent, rate-based tactical air traffic flow
management tool for the VATSIM network, scoped initially to Canadian airports.
Its job is to:

1. **Collect** live traffic and airport activity data from VATSIM.
2. **Detect** when demand at a constrained airport exceeds capacity (or a manual
   regulation is in effect) and **compute per-callsign Calculated Take-Off Times
   (CTOTs)** that smooth the arrival stream.
3. **Serve** those CTOTs to the CDM EuroScope plugin via a wire-compatible
   replacement for `viff-system.network/etfms/restricted`.
4. **Archive** flight records in the ICAO A-CDM milestone model for post-event
   analysis (Runway Occupancy Time, achieved rates, ETA accuracy, EOBT quality,
   compliance distributions, etc.).

It is deployed on IONOS-class shared PHP hosting (no Docker, no background
daemons, no Redis) and is designed to run entirely under cron.

## 2. Non-goals

These are explicitly out of scope for v1 (and in some cases permanently):

- **En-route / airspace-based flow regulation.** We do airports only. ADEP and
  ADES filters, not waypoints or sector counts.
- **Deterministic GDP with Ration-By-Schedule.** See §9 for why. We run a
  rate-based tactical controller instead of a classical FAA TFMS GDP.
- ~~**Wind modelling / GRIB parsing.**~~ **Reversed v0.5.66.** Authoritative
  wind-corrected ELDT now ships via `WindEta::computeForFlight()` — pure-PHP
  multi-level GFS GRIB integration (250/300/500mb) feeding the WIND_GRIB
  cascade tier (conf 92). 3-phase model (climb/cruise/descent) since v0.6.42.
  Filed TAS still feeds the wind-neutral OBSERVED_POS fallback tier.
- **Authoring UI for restrictions.** vIFF or PERTI owns the flow-manager web
  form. atfm-tools consumes the resulting state, it doesn't compete for the
  authoring role.
- **Replacing PERTI for vATCSCC.** (PERTI itself was parked by its owner in
  2026-09 — see §6.5. This non-goal stands regardless.) atfm-tools is
  schema-compatible with PERTI
  but never a drop-in replacement. We target a much narrower scope.
- **VFR flight regulation.** VFR flights are filtered out of CTOT allocation.
- **ROT measurement for non-VATSIM traffic.** Everything is derived from what
  `data.vatsim.net` publishes.

## 3. High-level architecture

```
                         ┌──────────────────────────────────┐
                         │    data.vatsim.net (live feed)    │
                         └──────────────┬───────────────────┘
                                        │ every 5 min (allocator)
                                        │ every 60s adaptive (ROT)
                                        ▼
 ┌───────────┐           ┌──────────────────────────────────┐
 │ bookings. │──poll─────▶│     bin/ingest-vatsim.php       │
 │ vatcan.ca │  every 5m │  • filter to 7 Canadian airports │
 │ (events)  │           │  • upsert `flights` table         │
 └───────────┘           │  • append `position_scratch`      │
                         └──────────────┬───────────────────┘
                                        │
 ┌───────────┐                          │
 │ storage/  │  on-disk file polling    │
 │ imports/  │──────────────────────────┤
 │ ctots/    │   (CSV / JSON uploads)   │
 └───────────┘                          │
                                        ▼
                         ┌──────────────────────────────────┐
                         │   bin/compute-ctots.php          │
                         │   • read active restrictions      │
                         │   • read frozen CTOTs             │
                         │   • run priority-ladder allocator │
                         │   • update `flights.ctot_*`       │
                         │   • append `allocation_runs`      │
                         └──────────────┬───────────────────┘
                                        │
                                        ▼
                         ┌──────────────────────────────────┐
                         │   bin/rot-tracker.php            │
                         │   • adaptive state machine       │
                         │   • detect threshold crossings   │
                         │   • update `flights.a*` columns  │
                         │   • write to aar_calculations    │
                         └──────────────┬───────────────────┘
                                        │
                                        ▼
 ┌──────────────────────────────────────────────────────────┐
 │                      MySQL (ogzqox66_atfm)               │
 │  airports  runway_thresholds  airport_restrictions       │
 │  flights  position_scratch  allocation_runs              │
 │  event_sources  imported_ctots  aar_calculations         │
 └──────────────────────┬───────────────────────────────────┘
                        │
                        ▼
     ┌──────────────────────────────────────────────────────┐
     │    Slim 4 HTTP front-end (public/index.php)          │
     │                                                      │
     │    /cdm/etfms/restricted     → CDM plugin            │
     │    /cdm/airport              → CDM plugin            │
     │    /cdm/ifps/*               → CDM plugin (stubs)    │
     │    /api/v1/flight-information-region                  │
     │    /api/v1/flow-measure                               │
     │    /api/v1/plugin            → ECFMP plugin API mirror│
     │    /api/v1/airports          → admin                 │
     │    /api/v1/airport-restrictions → admin              │
     │    /api/v1/debug/*                                    │
     │    /map.html                 → Leaflet FIR map       │
     └──────────────────────────────────────────────────────┘
                        ▲
                        │ HTTP GET
                        │
                        ▼
               ┌─────────────────┐
               │   CDM plugin    │
               │   (EuroScope)   │
               │                 │
               │ <customRestricted
               │   url=".../cdm/
               │   etfms/restricted"/>
               └─────────────────┘
```

The pipeline is fully stateless across cron ticks. State lives in MySQL. Every
script can be interrupted, re-run, or replaced without corrupting anything.

## 4. Data model

All timestamps are UTC. String lengths follow PERTI's `adl_flight_*` conventions
where practical, to keep atfm-tools interoperable with PERTI's schema if we ever
want to push/pull data across.

### 4.1 `airports` — static config per airport

```
airports
├── id                       bigint PK
├── icao                     char(4) unique, e.g. 'CYHZ'
├── name                     varchar, e.g. 'Halifax / Stanfield Intl'
├── latitude                 double    -- airport reference point
├── longitude                double
├── elevation_ft             int       -- field elevation
├── base_arrival_rate        int       -- fallback rate (mvts/hr)
├── observed_arrival_rate    int null  -- computed from ROT data when sample_n > threshold
├── observed_rate_sample_n   int       -- how many observations inform it
├── observed_rate_updated_at datetime null
├── base_departure_rate      int
├── default_exot_min         int       -- ICAO EXOT: startup+pushback+taxi+queue, airport-wide fallback
├── default_exit_min         int       -- ICAO EXIT: airport-wide fallback taxi-in time
├── is_cdm_airport           boolean   -- runs full TOBT/TSAT/DPI protocol at the gate
├── arrived_geofence_nm      int default 5   -- radius for ARRIVED phase detection
├── final_threshold_nm       int default 10  -- distance from runway threshold = FINAL phase
├── active_config_name       varchar null    -- current runway config (e.g. '05/14', '24L+24R')
├── active_arr_rate          int null        -- operator-set arr rate from AAR page
├── active_dep_rate          int null        -- operator-set dep rate from AAR page
├── active_config_set_at     datetime null   -- when active config was last set
├── created_at, updated_at
```

Seeded at install time with the 7 Canadian airports we track. `base_arrival_rate`
and `base_departure_rate` are updated by `seed-airports.php` on every deploy.
`active_arr_rate` / `active_dep_rate` are set by the AAR page via
`POST /api/v1/active-config` and are the **preferred rate** everywhere — all
consumers (dashboard, FSM, reports) read `active_arr_rate ?? base_arrival_rate`
as the single source of truth for the current rate.

### 4.2 `runway_thresholds` — per-direction landing ends

Each physical runway strip has **two rows** — one for each landing direction.
A flight landing on RWY 05 uses a different threshold coordinate than a flight
landing on RWY 23, even though they share the same pavement.

```
runway_thresholds
├── id                         bigint PK
├── airport_icao               char(4) FK → airports.icao
├── runway_ident               varchar(4), e.g. '05', '23L', '33R'
├── heading_deg                int       -- magnetic heading, e.g. 053 for RWY 05
├── threshold_lat              double    -- landing end of this direction
├── threshold_lon              double
├── opposite_threshold_lat     double    -- the other end of the strip, for length/polygon
├── opposite_threshold_lon     double
├── width_ft                   int default 200
├── elevation_ft               int null  -- differs from airport when runway is on a ridge
├── displaced_threshold_ft     int default 0
├── created_at, updated_at
│
├── unique (airport_icao, runway_ident)
```

Derived at query time:
- **Length** = haversine(threshold, opposite_threshold)
- **Centerline** = line segment between the two points
- **Runway polygon** = rectangle along centerline ± width_ft/2, for point-in-polygon
  checks during ROT state machine transitions

Seeded at install time from NAV CANADA AIP data.

### 4.3 `airport_restrictions` — rate reductions

A flow manager creates a row here when they want to regulate arrivals to a
specific airport. Mirrors vIFF's per-airport restriction model. When active,
an `airport_restrictions` row overrides `airports.observed_arrival_rate` and
`airports.base_arrival_rate` for the allocator's purposes.

```
airport_restrictions
├── id                           bigint PK
├── restriction_id               varchar(16) unique, auto-generated e.g. 'CYHZ11VP'
├── source                       varchar(12) default 'local'  -- local | viff (see §6.6)
├── source_ref                   varchar(64) null  -- upstream identity for mirrored rows
├── airport_id                   bigint FK → airports.id
├── runway_config                varchar(16) null  -- e.g. '05' or '05+14'; null = any
├── capacity                     int       -- reduced rate (mvts/hr)
├── reason                       varchar(32) default 'ATC_CAPACITY'
│                                -- ATC_CAPACITY | WEATHER | RUNWAY_CLOSED | STAFFING |
│                                -- EVENT | OTHER
├── op_level                     tinyint default 2  -- PERTI TMU OpLevel (1-4, see §8.5)
├── type                         varchar(8) default 'ARR'  -- ARR | DEP | BOTH
├── runway                       varchar(4) null  -- required if type=DEP
├── tier_minutes                 int default 120  -- lookahead window for eligible flights
├── compliance_window_early_min  int default 5
├── compliance_window_late_min   int default 5
├── start_utc                    time      -- HHMM time-of-day (daily recurring)
├── end_utc                      time      -- HHMM time-of-day
├── active_from                  datetime  -- when this row becomes eligible
├── expires_at                   datetime null  -- auto-purge 24h after last active window
├── created_at, updated_at
├── deleted_at (soft delete)
│
├── index (airport_id, type)
├── index (expires_at)
```

**Max 5-hour duration enforced** at the application layer (matches vIFF's
constraint). Auto-expired 24h after the last window, matching vIFF's retention.

### 4.4 `flights` — the analytical core

**One row per flight. Mutable in place.** Every 5-minute ingest cycle updates
the columns that changed. When the flight reaches a terminal state (ARRIVED or
WITHDRAWN), `finalized_at` is set and the row is frozen.

This replaces the append-only-snapshot approach I initially designed. Position
history is kept separately in `position_scratch` with short retention; only the
*derived milestones* (A-CDM times) are retained long-term on the flight record.

```
flights
├── id                         bigint PK
│
├── -- Identity
├── flight_key                 varchar(64) unique
│                              -- composite: cid|callsign|adep|ades|deptime
│                              -- matches PERTI's sp_Adl_RefreshFromVatsim composition
├── callsign                   varchar(16)
├── cid                        int
├── first_seen_at              datetime
├── last_updated_at            datetime
├── finalized_at               datetime null  -- terminal state reached
│
├── -- Aircraft / flight plan classification
├── aircraft_type              varchar(8) null   -- ICAO type, e.g. 'B738'
├── aircraft_faa               varchar(32) null  -- FAA format
├── wake_category              varchar(2) null   -- L/M/H/J
├── flight_rules               char(1) null      -- I/V/Y/Z
├── airline_icao               char(3) null      -- derived from callsign pattern
│
├── -- Route
├── adep                       char(4) null      -- ICAO departure
├── ades                       char(4) null      -- ICAO destination
├── alt_icao                   char(4) null      -- alternate
├── fp_route                   text null
├── fp_altitude_ft             int null
├── fp_cruise_tas              int null
│
├── -- Runway / gate (FIXM-aligned)
├── departure_runway           varchar(4) null
├── arrival_runway             varchar(4) null   -- detected from track or assigned
├── departure_gate             varchar(10) null
├── arrival_gate               varchar(10) null
│
├── -- A-CDM milestones (the analytical gold)
├── eobt                       datetime null     -- filed off-block time
├── tobt                       datetime null     -- target off-block (= eobt for non-CDM airports)
├── tsat                       datetime null     -- target start-up approval (computed)
├── ttot                       datetime null     -- target take-off (tsat + exot)
├── ctot                       datetime null     -- calculated take-off (allocator output)
├── asat                       datetime null     -- actual start-up approval (CDM/PERTI feed only — NEVER stamped from VATSIM ingest, no signal for it)
├── aobt                       datetime null     -- actual off-block (observed: first ingest cycle with GS > 0 at ADEP geofence, only if previous phase was pre-departure)
├── atot                       datetime null     -- actual take-off (threshold crossing)
├── eldt                       datetime null     -- estimated landing (computed)
├── eldt_locked                datetime null     -- ELDT snapshot at T-2h freeze (§7.1.3)
├── eldt_locked_at             datetime null     -- when the freeze happened
├── eldt_locked_source         varchar(16) null  -- ETA source tier at freeze time
├── eldt_perti                 datetime null     -- PERTI eta_utc snapshot at freeze (§8.5)
├── tldt                       datetime null     -- target landing time (allocator slot, see §8.4)
├── tldt_assigned_at           datetime null     -- when allocator set TLDT
├── aldt                       datetime null     -- actual landing, projected to the threshold from the last airborne sample (v0.7.42)
├── aldt_source                varchar(12) null  -- INTERP | CYCLE — how aldt was derived
├── aibt                       datetime null     -- actual in-block (stationary at gate)
│
├── -- Planned vs actual (derived, populated on state transitions)
├── planned_exot_min           int null          -- copied from airport.default_exot_min
├── actual_exot_min            int null          -- AXOT (Actual Taxi-Out Time per EUROCONTROL A-CDM Manual): atot - aobt, capped 1-60 min. Column name is legacy; canonical name is AXOT.
├── planned_exit_min           int null
├── actual_exit_min            int null          -- AXIT (Actual Taxi-In Time per EUROCONTROL A-CDM Manual): aibt - aldt, capped 1-60 min. Column name is legacy; canonical name is AXIT.
│
├── -- Regulation state
├── ctl_type                   varchar(32) null  -- AIRPORT_ARR_RATE | AIRPORT_DEP_RATE | EVENT_BOOKED | IMPORTED_CTOT | NONE
├── ctl_element                varchar(16) null  -- which airport ICAO bound this flight
├── ctl_restriction_id         varchar(16) null  -- FK to airport_restrictions.restriction_id
├── delay_minutes              int null          -- ctot - ttot delta (positive if delayed)
├── delay_status               varchar(16) null
│                              -- ON_TIME | DELAYED | COMPLIANT_DEPARTED | NON_COMPLIANT |
│                              -- WITHDRAWN | EXEMPT
│
├── -- State machine
├── phase                      varchar(16) null
│                              -- PREFILE | FILED | TAXI_OUT | DEPARTED | ENROUTE |
│                              -- DESCENT | ARRIVING | FINAL | ON_RUNWAY | VACATED |
│                              -- TAXI_IN | ARRIVED | GO_AROUND | DISCONNECTED | WITHDRAWN
├── phase_updated_at           datetime null
│
├── -- Last known position (updated in place, not historical)
├── last_lat                   double null
├── last_lon                   double null
├── last_altitude_ft           int null
├── last_groundspeed_kts       int null
├── last_heading_deg           int null
├── last_position_at           datetime null
│
├── -- Disconnect handling
├── first_disconnect_at        datetime null     -- when we last stopped seeing it
├── reconnect_count            int default 0     -- how many times we've reanimated it
│
├── created_at, updated_at
│
├── index (callsign)
├── index (cid)
├── index (adep, phase)
├── index (ades, phase)
├── index (finalized_at)
├── index (phase, last_updated_at)
```

**Finalization rules:**
- `ARRIVED` (terminal): last position within `arrived_geofence_nm` of ADES,
  groundspeed ≤ 5 kt, stable for ≥ 10 min. Set `aibt` and `finalized_at = now`.
- `WITHDRAWN` (terminal, admin timeout): DISCONNECTED for > 10 hours.
  `finalized_at = first_disconnect_at + 10h`. Triggered by daily cleanup cron.
- Any other terminal event (emergency diversion, flight plan cancellation, etc.)
  is not separately modelled — it either ends in ARRIVED or times out into
  WITHDRAWN.

**Reanimation**: if a DISCONNECTED flight's `flight_key` reappears in the
VATSIM feed, we resume updating in place. Increment `reconnect_count`, clear
`first_disconnect_at`, set `phase` based on new position.

### 4.5 `position_scratch` — short-retention position history

Feeds the ROT state machine and allows back-referencing recent trajectory for
debugging or ETA refinement. **Purged aggressively** — 48 hours retention, no
long-term archive.

```
position_scratch
├── id                         bigint PK
├── flight_id                  bigint FK → flights.id
├── lat, lon                   double
├── altitude_ft                int
├── groundspeed_kts            int
├── heading_deg                int
├── observed_at                datetime
│
├── index (flight_id, observed_at)
├── index (observed_at)    -- for cleanup queries
```

Written by `bin/rot-tracker.php` during adaptive polling. Read by the same
script's state machine. Purged by `bin/cleanup.php` on a daily cron.

### 4.6 `allocation_runs` — allocator audit trail

One row per allocator cycle. Cheap (~300 rows/day), high debug value: "why did
this flight get this CTOT?" becomes queryable.

```
allocation_runs
├── id                         bigint PK
├── run_uuid                   varchar(36) unique
├── started_at                 datetime
├── finished_at                datetime
├── airports_considered        int
├── restrictions_active        int
├── flights_evaluated          int
├── ctots_frozen_kept          int      -- carried from previous runs
├── ctots_issued               int      -- new this run
├── ctots_released             int      -- compliance / departure / withdrawal
├── ctots_reissued             int      -- non-compliance
├── elapsed_ms                 int
├── notes                      text null
│
├── index (started_at)
```

### 4.7 `event_sources` — VATCAN event booking configuration

Admin-managed list of event codes to poll from `bookings.vatcan.ca`.

```
event_sources
├── id                         bigint PK
├── event_code                 varchar(16) unique   -- opaque, e.g. 'xXpFB'
├── label                      varchar(64)          -- display, e.g. 'CTP 2024'
├── start_utc                  datetime null
├── end_utc                    datetime null
├── active                     boolean default true
├── created_at, updated_at
```

Typically 0 rows. 1-5 rows during an event weekend. Admin adds a row when the
event organizer publishes the code, removes (or marks `active=false`) when the
event ends.

### 4.8 `imported_ctots` — file-uploaded CTOT ingestion

Supports pre-computed CTOT lists uploaded as files (CSV or JSON) to
`storage/imports/ctots/` on the server. Used when an event organizer or
external tool produces a canonical CTOT list that atfm-tools should serve
without running its own allocator for those flights.

```
imported_ctots
├── id                         bigint PK
├── source_file                varchar(255)    -- filename the row came from
├── source_label               varchar(64)     -- free-text label
├── source_uploaded_at         datetime
├── callsign                   varchar(16) null
├── cid                        int null
├── ctot                       datetime        -- absolute, not HHMM
├── most_penalizing_airspace   varchar(64) null
├── priority                   int default 100 -- lower number = wins over allocator output
├── valid_from                 datetime
├── valid_until                datetime
├── active                     boolean default true
├── created_at, updated_at
│
├── index (callsign, valid_from)
├── index (cid, valid_from)
```

**File format** (preferred JSON, same shape as VATCAN bookings + extras):

```json
[
  { "callsign": "ACA456", "cid": 810489, "ctot": "2026-04-11T18:47:00Z",
    "reason": "CYHZ-ARR", "valid_from": "2026-04-11T17:00:00Z",
    "valid_until": "2026-04-11T20:00:00Z" },
  { "cid": 123456, "ctot": "2026-04-11T18:49:00Z", "reason": "CYHZ-ARR" }
]
```

CSV supported as well, columns: `callsign,cid,ctot,reason,valid_from,valid_until`.
Either `callsign` or `cid` must be present; matching uses whichever is given.

**Ingestion**: every allocator cycle, scan `storage/imports/ctots/` for files
modified since last ingest, parse and upsert into `imported_ctots`. Files are
moved to `storage/imports/ctots/processed/` after ingestion to avoid re-parsing.

**Priority**: imported_ctots rows with lower `priority` value override allocator
output for the same callsign. Default priority 100, so imported rows with
priority 10 always win. This lets you say *"for this event, use this
manually-curated CTOT, ignore the allocator"* without disabling the allocator
globally.

### 4.9 `aar_calculations` — rolling AAR derivations

Optional table. Written by `bin/compute-aar.php` on a daily cron. Reads from
observed ROT data (threshold crossings, approach speeds) and computes per-airport
per-runway AAR per the ICAO 9971 Part II App II-B formula.

```
aar_calculations
├── id                         bigint PK
├── airport_icao               char(4)
├── runway_ident               varchar(4)
├── window_start               datetime
├── window_end                 datetime
├── mean_threshold_gs_kts      int
├── mean_spacing_nm            double
├── computed_aar               int      -- GS / spacing, rounded down
├── sample_count               int
├── confidence_pct             int
├── preceding_wake             char(1) null  -- L/M/H/J — for wake-pair AARs later
├── follower_wake              char(1) null
├── created_at
│
├── index (airport_icao, window_end)
```

Used to update `airports.observed_arrival_rate` when `sample_count` crosses a
threshold (default 100 observations in the window). Until that threshold,
`base_arrival_rate` is used.

## 5. Vocabulary

atfm-tools touches four different flow-management systems (ICAO A-CDM, FAA TFMS,
Eurocontrol CFMU, VATSIM conventions), each with overlapping but inconsistent
terminology. The internal code and this document use the **ICAO A-CDM
milestone names** (EOBT, TOBT, TSAT, TTOT, CTOT, ATOT, AOBT, ELDT, CTA, ALDT,
AIBT) as the primary vocabulary.

Adapter layers at the HTTP edge translate to/from other systems' field names:

- `/cdm/etfms/restricted` emits `{callsign, ctot, atfcmData.mostPenalisingRegulation, mostPenalizingAirspace}` —
  the CDM plugin's expected shape. Our internal `ctot` → CDM's `ctot` (same
  concept, same field name, lucky coincidence). As of rpuig2001/CDM v2.28
  (2026-04-18) the plugin reads the nested British-spelled
  `atfcmData.mostPenalisingRegulation`; we emit both that and the legacy
  flat `mostPenalizingAirspace` for the transition window.
- `/api/v1/plugin` mirrors ECFMP/flow's PluginApiController. Our internal
  `ctot` → ECFMP's `measure.value` or `starttime/endtime` depending on context.
- Future PERTI integration uses `ctd_utc` / `cta_utc` in the PERTI SWIM shape.

All term definitions, cross-references, and FAQs live in
[GLOSSARY.md](GLOSSARY.md). Read that before this section makes you dizzy.

## 6. Ingestion

Five data sources feed atfm-tools. Each has its own cron entry-point script.

### 6.1 VATSIM live feed — `bin/ingest-vatsim.php`

**Source**: `https://data.vatsim.net/v3/vatsim-data.json` (public, no auth, ~3 MB
JSON snapshot updated every ~15 s by VATSIM).

**Cadence**: every 5 minutes via cron. Does not hit the endpoint more than once
per 5 min even if invoked more frequently.

**Filter**: pilots where `flight_plan.departure` OR `flight_plan.arrival` is in
our 7 configured airports.

**Actions per pilot**:
1. Compute `flight_key` (composite `cid|callsign|adep|ades|deptime`).
2. UPSERT into `flights` table keyed by `flight_key`.
3. Update A-CDM milestone fields as they become observable:
   - `eobt`: from `flight_plan.deptime` (once on first FILED observation)
   - `aobt`: first ingest cycle with GS > 0 at ADEP geofence (pushback detection), **only if** previous phase was PREFILE/FILED/TAXI_OUT (never backfilled from mid-cruise sightings, which would produce garbage EXOT). `asat` is never stamped from VATSIM ingest — no signal for it.
   - `atot`: first time altitude > 200ft AGL near ADEP
   - `aldt`: touchdown, interpolated inside the observation bracket — the last airborne sample projected forward to the nearest threshold at its own groundspeed. Falls back to the first on-ground cycle (`aldt_source=CYCLE`) when that sample wasn't short final. The old first-cycle stamp ran a median 1.1 min late.
   - `aibt`: first stationary observation near ADES
4. Update `last_*` position fields.
5. Compute `phase` from position / groundspeed / altitude / proximity.
6. Update `phase_updated_at` if phase changed.
7. Set `first_seen_at` if not set.

**Reanimation logic**: if a pilot is in the current snapshot but the flight
record's `phase = DISCONNECTED`, clear `first_disconnect_at`, increment
`reconnect_count`, recompute phase from the new observation.

**Missing pilots**: any flight with `phase NOT IN (ARRIVED, WITHDRAWN)` that's
not in the current snapshot gets `phase = DISCONNECTED` and `first_disconnect_at
= now` (if not already set). It stays DISCONNECTED until either reanimated or
the daily cleanup flips it to WITHDRAWN.

### 6.2 VATCAN event bookings — `bin/ingest-events.php`

**Source**: `https://bookings.vatcan.ca/api/event/{event_code}` (public, no auth).

**Cadence**: every 5 minutes via cron, but only calls the endpoint for rows in
`event_sources` where `active = true`.

**Response shape**: bare JSON array of `{cid: int, slot: string}` entries, where
`slot` is HHMM format. Error responses are `{error: "..."}`.

**Actions**: for each row, upsert a matching `imported_ctots` row with
`source_file = 'vatcan:' + event_code`, `priority = 50` (higher than file
imports by default), `valid_from` = event start, `valid_until` = event end.

### 6.3 File-based CTOT imports — `bin/ingest-imports.php`

**Source**: files in `storage/imports/ctots/` on the server, uploaded via SFTP
or `POST /api/v1/admin/ctot-imports` (future endpoint).

**Cadence**: every 5 minutes, scanning the directory for new / modified files.

**Formats accepted**:
- `.json`: JSON array matching the schema in §4.8
- `.csv`: headers `callsign,cid,ctot,reason,valid_from,valid_until`

**Actions**: parse, upsert to `imported_ctots`, move processed files to
`storage/imports/ctots/processed/<date>/`.

### 6.4 ROT tracking — *retired in v0.4.7*

v0.4.0 shipped `bin/rot-tracker.php` and `bin/compute-aar.php` to derive
runway-occupancy times and a data-driven AAR from `position_scratch`
history. v0.4.7 retired the whole pipeline because the project doesn't
need that precision: AAR comes from operator knowledge
(`airports.base_arrival_rate`), the value of the system is in **slot
allocation against a declared rate** (CtotAllocator), not in deriving
the rate from observations.

What's left:
- `position_scratch` writes from `VatsimIngestor` continue (cheap,
  useful for the dashboard map and any future debugging)
- `bin/cleanup.php` still purges scratch after 48 h
- `flights.actual_exit_min` and `flights.actual_exot_min` still hold
  AXOT/AXIT measurements for the reports page

What's gone:
- `bin/rot-tracker.php`, `bin/compute-aar.php`
- `src/Allocator/RotTracker.php`, `src/Allocator/AarComputer.php`
- `src/Models/RotObservation.php`, `src/Models/AarCalculation.php`
- The `rot_observations` and `aar_calculations` tables stay on
  already-deployed databases (idempotent migration left them alone),
  but no code reads or writes them. Drop manually if you want the
  space back.

The cyhz-rot-collector reference implementation (Python, daemon-style,
adaptive sub-minute polling) remains the right way to measure ROT
precisely, and is the recommended path if a future need for real ROT
data emerges.

### 6.5 PERTI SWIM live feed — dead (2026-09)

PERTI was parked by its owner over hosting cost. `perti.vatcscc.org` returns
`503 {"error":"Service suspended","mode":"freeze"}` and there is no ADL to
consume. Nothing was ever built on it beyond the QA comparison, so nothing
breaks: we always ingested the VATSIM feed directly.

What remains of it in the codebase:
- `eldt_perti` — historical snapshots only, never written again. Kept so old
  accuracy rows still render.
- The PERTI-shaped field names on `/api/v1/flights` (`ctd_utc`, `cta_utc`,
  `deptime`, …) — that is the CDM plugin wire contract, unrelated to the
  upstream system's health. Unchanged.

### 6.6 vIFF constraint mirror — `bin/ingest-viff-restrictions.php`

Reads vIFF's published arrival constraints and mirrors them into
`airport_restrictions` so our allocator can issue CTOTs against a regulation a
human authored in vIFF. **Disabled unless `VIFF_RESTRICTIONS_ENABLED=true`.**

```
GET https://viff-system.network/etfms/restrictions?type=ARR   (public, no auth)
[{"airspace":"CYHZ","type":"ARR","capacity":20,"runway":""}, ...]
```

The division of labour, and why it is this way round: vIFF's A-CDM only runs at
airports where a controller has claimed master in the CDM plugin, so it
sequences nothing in Canada most of the time. We ingest every in-scope flight
regardless of who is online. **vIFF holds the constraint; we allocate.** See
`docs/VIFF-INTEGRATION.md` for the live test that established this.

The feed carries no id, window or reason — it states what is active *now*, the
same authoritative-list semantics as the CTOT list we serve the plugin. So
presence means active and absence means lifted, encoded as rows with an
always-open HHMM window that are deleted when they stop being published.

Deliberate properties:

- **Most restrictive capacity wins** when an airport appears more than once
  (vIFF publishes one row per overlapping window). Under-delivering slots is
  recoverable; over-delivering is not.
- **A failed fetch releases nothing.** An unreadable feed is not an instruction
  to lift a regulation.
- **Only touches rows it authored** (`source='viff'`). An FMP regulation
  created in our dashboard is never modified or deleted by the mirror.
- **ARR only, in-scope airports only.**

### 6.7 Pilot TOBT from the VDGS — `bin/ingest-viff-tobt.php`

The CDM plugin's default private message sends every pilot to `vats.im/vdgs`,
where they can declare a TOBT. That value is stored in vIFF. If we never read
it, a pilot who correctly declares "ready at 1750" gets a slot computed from
our proxy's 1735 — and neither system surfaces the disagreement. Observed live
on 2026-09-02: the VDGS said the start-up window was open, we said 13 minutes
to go, for the same aircraft.

```
GET https://viff-system.network/ifps/depAirport?airport=CYHZ   (public, per airport)
  "tobt":"1750","obt":"1750","reqTobt":"1750",
  "cdmData":{"reqTobt":"1750","reqTobtType":"PILOT","confirmed":true}
```

`cdmData.reqTobtType` gives attribution — PILOT or ATC — so we adopt only human
declarations. A vIFF-derived value is their proxy competing with ours, and ours
is calibrated on our own traffic (see the TOBT proxy in §7).

Stored as `tobt_source='cdm'`, which the ingestor already treats as sticky
against EOBT jitter, with TSAT/TTOT recascaded immediately rather than waiting
a cycle. Skipped once `atot` is set — a TOBT after takeoff is meaningless.

**Disabled unless `VIFF_PILOT_TOBT_ENABLED=true`**: it moves TTOT and therefore
any CTOT.

### 6.8 NAV CANADA NOTAMs (CFPS) — `bin/ingest-navcanada-notams.php`

One request per FIR (`NAVCAN_NOTAM_SITES`, default `CZQM,CZQX,CZUL`) every
30 min to NAV CANADA's CFPS:

```
GET https://plan.navcanada.ca/weather/api/alpha/?alpha=notam&site=CZQM   (public, no auth)
```

`site=<FIR>` returns every NOTAM located in the FIR, aerodromes included. CFPS
accepts one site per `site=` parameter. Each item's `text` is itself JSON with
the ICAO NOTAM under `raw`. Not used by the allocator — the outputs are static
files for controller tools:

| File | Consumer | Content |
|---|---|---|
| `public/topsky/aup.txt` | TopSky `HTTP_AUP_URL` + `ACTIVE:AUP:<id>` | Area activation periods worked out from B) C) D) |
| `public/topsky/notam/<FIR>.txt` | TopSky custom NOTAM source | Raw NOTAMs with real line breaks, wrapped in `<NOTAM>…</NOTAM>` |
| `public/topsky/notamj/<FIR>.txt` | TopSky custom NOTAM source (CFPS prefix/suffix) | Same NOTAMs in CFPS's `{\"raw\" : \"…\", \"english\"` shape, real line breaks |
| `public/rsc.html` | controllers | Pick runways in use, copy a clean one-line RSC for the vATIS NOTAMs field |
| `public/rsc/<ICAO>.txt` / `.json`, `index.json` | vATIS / anyone | Latest RSC per aerodrome, English part |
| `public/topsky/status.json` | humans | Fetch status, areas, deactivations, D) fallbacks |

Why: TopSky reading CFPS directly matches the area name but sets no times,
because it receives the JSON `\n` escapes instead of line breaks (seen
2026-12-13 in TopSky's `notamLogD.txt`).

Deliberate properties:

- **A failed fetch empties nothing.** Last good response per FIR is cached in
  `tmp/navcan-notams/` and the outputs are rebuilt from it.
- **Atomic writes** (temp + rename) — TopSky never reads a half-written file.
- **Unparseable D) falls back to the whole B)–C) window** and is listed in
  `status.json`. Active-too-long is the safe direction.
- Area NOTAMs = Q-code subject R?/W?, condition CA or LW, and an area ID
  (`CYR/CYD/CYA nnn`) in the English E). Condition CD (deactivated) is only
  reported: AUP cannot switch an area off.
- Bilingual NOTAMs are published English-only: the `FR:` part of E) is dropped, as is the
  RSC NOTAMs end before `ADDN NON-GRF/TALPA INFO:` (that section, CRFI and taxiway/apron
  remarks, is discarded).
- Generated files are gitignored, so `deploy.sh` never sees them.
- vATIS cannot merge fetched text into a template (its external-generator URL
  replaces the whole ATIS), so each RSC `.json` carries a `vatis` field with
  `<br>` line breaks, ready for a generator.

## 7. Flight lifecycle state machine

```
                          ┌─────────┐
  (first observation)─────▶ PREFILE │  (flight plan filed, pilot offline)
                          └────┬────┘
                               │  pilot connects
                               ▼
                          ┌─────────┐
                          │  FILED  │  (pilot visible, GS = 0, at ADEP)
                          └────┬────┘
                               │  GS > 0
                               ▼
                          ┌─────────┐
                          │TAXI_OUT │  (GS > 0, on ground, within ADEP geofence)
                          └────┬────┘
                               │  GS > 50, altitude climbing
                               ▼
                          ┌─────────┐
                          │DEPARTED │  (just airborne, still low)
                          └────┬────┘
                               │  altitude > 2000 AGL, > 40 nm from ADES
                               ▼
                          ┌─────────┐
                          │ ENROUTE │
                          └────┬────┘
                               │  altitude drops > 3000 ft below filed
                               │  cruise, still > 40 nm from ADES
                               ▼
                          ┌─────────┐
                          │ DESCENT │  (past TOD, 40–200 nm from ADES)
                          └────┬────┘
                               │  within 40 nm of ADES
                               ▼
                          ┌─────────┐
                          │ARRIVING │
                          └────┬────┘
                               │  within 10 nm of runway threshold,
                               │  heading aligned ±15° with runway,
                               │  altitude < 3000 AGL
                               ▼
                          ┌─────────┐
                          │  FINAL  │──────┐
                          └────┬────┘      │  altitude climbing
                               │            │  > threshold_elev + 500
                               │  point in   ▼
                               │  runway  ┌──────────┐
                               │  polygon │GO_AROUND │──┐
                               │          └─────┬────┘  │
                               │                │        │
                               │         (re-enters      │
                               │          ARRIVING)      │
                               ▼                         │
                          ┌───────────┐◀────────────────┘
                          │ ON_RUNWAY │
                          └─────┬─────┘
                                │  point leaves polygon, still on ground
                                ▼
                          ┌─────────┐
                          │ VACATED │
                          └────┬────┘
                                │  still inside airport geofence, GS > 0
                                ▼
                          ┌─────────┐
                          │TAXI_IN  │
                          └────┬────┘
                                │  GS = 0, within arrived_geofence_nm, stable 10 min
                                ▼
                          ┌─────────┐
                          │ ARRIVED │  (TERMINAL — finalized_at set)
                          └─────────┘

  At any non-terminal phase, the flight may transition to:
                          ┌────────────────┐
                          │  DISCONNECTED  │  (transient — can re-animate)
                          └───────┬────────┘
                                  │  10h with no reappearance
                                  ▼
                          ┌───────────┐
                          │ WITHDRAWN │  (TERMINAL, admin timeout)
                          └───────────┘
```

**DISCONNECTED is not terminal.** Long-haul sim pilots routinely disconnect for
multi-hour sleep breaks in the middle of transatlantic flights. If the same
`flight_key` reappears, we resume at whatever phase the current position
implies, without regression.

**flight_key changes** (pilot refiles with different `deptime` or ADES) create a
new flight record. The old one ends up WITHDRAWN after 10 h.

## 7.1 ETA estimation cascade

VATSIM's data feed does not publish a computed ETA. The allocator needs
a usable arrival time for every flight inbound to a regulated airport.
`src/Allocator/EtaEstimator.php` implements a multi-tier cascade and
returns the highest-tier estimate it can compute:

| Tier | Source | Applies when | Formula | Confidence |
|---|---|---|---|---|
| **0** | **WIND_GRIB** | Airborne, in GRIB grid, route resolves | `now + 3-phase wind integration (climb/cruise/descent)` | 92 |
| **1** | **OBSERVED_POS** | Flight is airborne with known lat/lon | `now + descent_aware_eta(pos, dest, filed_TAS‖GS, alt, type)` | 85–88 |
| **2** | **FILED (airborne)** | Airborne fallback when position unusable | `ATOT + filed enroute_time` | 85 |
| **3** | **FILED (ground)** | Pilot filed `enroute_time` (HHMM), on ground | `EOBT + taxi + enroute_time` | 90 |
| **3b** | **FIR_EET** | ICAO EET/ remarks present | `EOBT + Σ(EET) + taxi + approach` | 80 |
| **4** | **CALC_FILED_TAS** | On ground, filed `cruise_tas` plausible (120-650 kt) | `EOBT + taxi + descent_aware_eta(adep, dest, TAS, FL, type)` | 70 |
| **5** | **CALC_TYPE_TAS** | On ground, aircraft_type in `AircraftTas::TABLE` | `EOBT + taxi + descent_aware_eta(adep, dest, type_TAS, FL, type)` | 55 |
| **6** | **CALC_DEFAULT** | On ground, unknown type | `EOBT + taxi + descent_aware_eta(adep, dest, 430, FL350, default)` | 40 |
| —  | **NONE** | No EOBT, no position, or unknown ADEP coords | (skip flight this cycle) | 0 |

### 7.1.1 Descent-aware ETA (v0.5.6+)

All tiers use `Geo::etaMinutesWithDescent()` which models a standard
3-degree descent profile with published speed constraints:

```
Segment              Distance       Speed                Source
─────────────────────────────────────────────────────────────────
0-2 nm               2 nm           ~140 kt (Vref)       Final approach
2-5 nm               3 nm           ~180 kt avg          Deceleration segment
5-10 nm              5 nm           ~220 kt              3000 AGL at 10nm (3°)
10-20 nm             10 nm          220 kt               Approach speed limit
20 nm - FL100 dist   varies         250 KIAS             Regulatory (mandatory)
FL100 - TOD          varies         IAS_high (type)      Type-specific descent
TOD - position       varies         cruise GS            Observed or filed
```

**TOD calculation**: `altitude_above_airport / 318` nm (3° glidepath =
318 ft per nm).

**Type-specific descent IAS** (`AircraftTas::descentIasHigh()`):

| Type family | Descent profile | IAS above FL100 |
|---|---|---|
| B77W, B789, B744, B748 | M0.84/310/250 | 310 KIAS |
| A359, A35K, A388 | M0.85/300-310/250 | 300-310 KIAS |
| A320, A321, A20N, A21N | M0.78/300/250 | 300 KIAS |
| B738, B38M, B737 | M0.78/280/250 | 280 KIAS |
| CRJ, E-Jets | M0.74-78/270-290/250 | 270-290 KIAS |
| Default | —/280/250 | 280 KIAS |

Data sourced from PMDG, iniBuilds, and similar study-level sim aircraft
performance profiles. IAS is converted to approximate GS using a 1.2x
TAS correction factor for the FL200 average altitude.

**Validation**: TSC756 (LPPR→CYYZ, A332) at 125nm/FL384 — old model
predicted 19.7 min (great-circle/GS), new model predicted 30.6 min,
actual was 36 min. Improvement from 16 min error to 5 min error.

### 7.1.2 Taxi time estimation

Taxi time comes from zone-based lookup (`src/Allocator/TaxiZones.php`)
using apron polygons from the vIFF CDM configuration
(`data/taxizones.txt`). Each zone defines a bounding box for an apron
area at an airport, with taxi time in minutes per apron × runway
combination. Falls back to `airports.default_exot_min` when no zone
matches the aircraft position.

### 7.1.3 ELDT freeze for validation

The ingestor snapshots the current ELDT once per flight when it first
enters the validation horizon (T-2h / 122 min before predicted landing
to account for 2-min cron cadence, freeze window 118..122 min,
AND at least 5 min in ENROUTE phase for GS stabilisation). Stored as
`eldt_locked` + `eldt_locked_at` + `eldt_locked_source`. After ALDT
is observed, `ALDT - eldt_locked` is the prediction-quality KPI
surfaced in the reports page as ELDT bias / ELDT ±3%.

At freeze time `eldt_perti` used to be snapshotted alongside for a three-way
comparison; PERTI is dead (§6.5) so that column is historical only — see §8.6.

TLDT (the allocator's slot decision) is frozen at assignment and never
revised. `ALDT - TLDT` measures slot fidelity.

### 7.1.4 FLS-NRA detection

"Filed, Not Reported Airborne." When a flight has EOBT in the past,
no ATOT, no CTOT, and phase is still PREFILE/FILED, and now exceeds
EOBT + planned_exot + 10 min grace, the ingestor flags
`delay_status = FLS_NRA`. Mirrors vIFF's status logic. Rendered as a
yellow warning badge in the dashboard.

### 7.1.5 Wind-corrected ELDT (3-phase, v0.6.42+)

`src/Allocator/WindEta.php` is the WIND_GRIB tier (conf 92). Pure-PHP
multi-level GFS GRIB integration — no Python, no numpy. Downloads a 1°
subregion (LAT 15–70, LON -170 to +30) at three pressure levels (250mb
≈ FL340, 300mb ≈ FL300, 500mb ≈ FL180) from NOAA NOMADS in one HTTP
call, cached 6h.

The route from current position to threshold is split into four segments,
each integrated per grid cell at the wind level appropriate to its
altitude band:

| Phase | Wind grid | Avg TAS | Distance basis |
|-------|-----------|---------|----------------|
| Climb (if still climbing) | 500mb | `cruiseTas × 0.80` | `(cruiseAlt − curAlt) / 300` ft/nm |
| Cruise | level closest to `cruiseAlt` | filed or type TAS | remainder to TOD |
| Descent above FL100 | 500mb | `descentIasHigh × 1.30` | `(cruiseAlt − 10000) / 318` |
| Below FL100 | (no wind, profile only) | 140-250 kt schedule | `fl100AGL / 318` + 20 nm approach |

If 500mb is unavailable, the cruise-level grid is used as fallback for
climb/descent. If the flight is outside the GRIB bounds, climb+descent
sums exceed total route, or route resolution fails → null and the
cascade falls through to OBSERVED_POS.

Prior to v0.6.42 only the cruise phase had wind applied; descent used a
no-wind geometric model. Observed effect was a systematic ~−4 min early
bias on the WIND_GRIB tier and ~−7 min on OBSERVED_POS, consistent with
~15-25 kt of uncounted descent-layer tailwind over ~15 min of descent.
Short-haul flights (<90m, dominated by climb+descent) barely benefited
from GRIB before this change.

`eldt_wind` is also written as a column on the flights table so the ELDT QA
page (`public/perti.html`, path kept) can compare our ELDT against GRIB and
against ALDT. `bin/compute-wind-eldt.php` runs the same logic as a standalone
batch cron.

## 8. Allocation algorithm — TLDT-primary (v0.5.0+)

Runs every 2 minutes via `bin/compute-ctots.php`. The conceptual model:

```
ELDT  → prediction       (EtaEstimator, refreshed every ingest cycle)
TLDT  → control decision  (allocator assigns a landing slot)
CTOT  → enforcement       (derived from TLDT for ground-bound flights)
ALDT  → truth             (observed)
```

TLDT is the primary allocation primitive. Every inbound within the
restriction's tier window gets a TLDT. CTOT is derived for ground
flights as the back-calculated departure time that achieves the
assigned TLDT. Airborne flights receive a TLDT but no CTOT.

### 8.1 Top-level flow

```
for each airport with an active restriction:
    determine effective capacity (§9)
    slot_sec = 3600 / capacity (seconds per slot)
    tier_cutoff = now + restriction.tier_minutes

    1. Validate existing TLDTs (frozen-slot carryover):
         - flights with TLDT set from prior runs
         - DISCONNECTED: release slot (clear TLDT + CTOT)
         - DEPARTED with CTOT: compute compliance (COMPLIANT/NON_COMPLIANT)
         - Ground, CTOT expired: release for re-allocation
         - Valid: keep the slot reserved

    2. Imported CTOTs (event/file sources):
         - honour as fixed reservations
         - derive TLDT from CTOT_imp + ETE + EXOT
         - reserve the slot

    3. Pack remaining inbounds into the rate ladder:
         - all flights (airborne + ground) without TLDT
         - within tier_cutoff
         - airborne first (immovable — TLDT = ELDT, see §8.4)
         - then ground within CTOT scope (movable — §8.5)
         - sorted by ELDT ascending within each group
         - for each: find next free slot from ELDT forward
         - write TLDT + tldt_assigned_at

    4. Derive CTOT for ground flights:
         - only when TLDT delay >= 5 min
         - CTOT = TTOT + delay_seconds
         - airborne flights: TLDT only, no CTOT (controller handles)

    5. Beyond tier: skipped. Re-evaluated next cycle when they enter tier.
```

### 8.2 Compliance and freezing

Once a CTOT is issued:

- It is **frozen** for the duration of the compliance window.
- Compliance check: `now BETWEEN (ctot - compliance_window_early_min) AND
  (ctot + compliance_window_late_min)`.
- If the flight takes off within the window → COMPLIANT_DEPARTED, slot released
  for next-cycle compression.
- If `now > ctot + compliance_window_late_min` and the flight is still on
  ground → NON_COMPLIANT, slot released, flight re-enters the candidate pool
  with a new CTOT.
- If the flight withdraws → slot released, flight marked WITHDRAWN after 10 h.

### 8.3 No popup reserves

Unlike real FAA GDPs, atfm-tools does **not** reserve slots for pop-up traffic.
Rationale: on VATSIM, every flight is essentially a popup (no commercial
schedule, no advance demand forecast). Reserving slots would create a gameable
two-tier system with no principled population to justify it. One queue,
strict EOBT-order CASA, no reserves.

### 8.4 TLDT semantics — immovable vs movable slots

Both sources write to the same `tldt` column. The allocator does not
distinguish origin — a slot is a slot.

1. **Frozen ELDT (airborne)**: for flights already airborne, TLDT = the
   physics-derived ELDT at assignment time. These slots are **immovable** —
   the aircraft is committed to its trajectory and cannot be delayed via
   departure hold. The allocator lays these down first as fixed obstacles
   in the rate ladder.

2. **GDP / tactical CTOT (ground)**: for flights still on the ground within
   CTOT scope (§8.5), TLDT = allocator-assigned landing slot. These slots
   are **movable** — the ground flight's departure is delayed so it arrives
   at the assigned TLDT. The allocator fits these into remaining capacity
   after immovable slots are placed.

The two-pass structure (immovable first, then movable) ensures airborne
traffic is never penalised and ground delays absorb the full regulation
burden.

### 8.5 CTOT scope by OpLevel

The `op_level` on `airport_restrictions` (PERTI-compatible OpLevel taxonomy)
controls how far upstream the allocator reaches for CTOT-eligible flights:

| OpLevel | Label | CTOT scope |
|---------|-------|------------|
| 1 | Steady State | No CTOTs issued. TLDT from frozen ELDT only (monitoring mode). |
| 2 | Localized | CTOTs for ground flights at **adjacent airports** (FirMap adjacency, §OpLevel in `src/Allocator/FirMap.php`). Covers short-haul domestic. |
| 3 | Regional | CTOTs for ground flights with **ETE < 2 h** to the constrained airport. Broader reach than Level 2. |

**Long-haul airborne flights** (ETE > 2 h at time of slot assignment) are
always exempt from CTOTs regardless of OpLevel. They receive a TLDT (from
frozen ELDT) but never a CTOT — the flight is already committed and
departure delay is meaningless.

### 8.6 PERTI ETA comparison — retired (2026-09)

The `eldt_perti` column snapshotted PERTI's `eta_utc` at ELDT freeze time
(§7.1.3) for three-way accuracy comparison. PERTI is dead (§6.5), so the
column is now historical only: nothing writes it, and rows created after
2026-09 carry null. It was always informational — the allocator never
consumed it. The surviving external comparator is SimBrief (`eldt_simbrief`),
which is advisory: dispatch OFPs are filed hours before pushback.

## 9. Capacity model (AAR derivation)

### 9.1 Sources of truth, in order

For each allocator run, the effective capacity of an airport is determined by:

1. If an **`airport_restrictions`** row is active AND its `capacity` field is
   set → use that.
2. Else if **`airports.observed_arrival_rate`** is populated → use that.
   (`bin/compute-aar.php` only writes this column when its sample count
   meets the promotion threshold, so any non-null value is trustworthy.)
3. Else use **`airports.base_arrival_rate`** (operator-configured fallback, e.g.
   copied from vIFF's published value).

### 9.2 How observed rates are computed

The ICAO 9971 Part II Appendix II-B formula:

```
AAR = round_down( mean_ground_speed_at_threshold_kts / mean_spacing_between_aircraft_nm )
```

`bin/compute-aar.php` runs daily (`src/Allocator/AarComputer.php`) and:

1. Reads the last 24 h of `rot_observations` rows where `event_type = 'ARR'`,
   grouped by `(airport_icao, runway_ident)`.
2. Computes inter-arrival gaps between consecutive `threshold_at` timestamps
   on the same runway. Drops outliers — gaps > 30 min (flow lull, not
   spacing) and gaps < 30 s (data error / duplicate).
3. Computes `mean_threshold_gs_kts` from the observations' `threshold_gs_kts`
   field. Falls back to 130 kt when no GS data is present.
4. Derives `mean_spacing_nm = (mean_gs / 3600) × mean_inter_arrival_sec`.
5. Applies the formula: `AAR = ⌊mean_gs / mean_spacing⌋`. Algebraically
   this equals `3600 / mean_inter_arrival_sec`, but storing both forms
   preserves traceability to the canonical ICAO formula and lets us
   inspect spacing trends independently of arrival counts.
6. Writes one `aar_calculations` row per (airport, runway, 24h-window).
   `confidence_pct` ramps linearly from 0 to 100 as `sample_count` grows
   from 0 to `MIN_SAMPLES_FOR_PROMOTION × 5` (= 100).
7. Promotes the highest-sample-count runway's AAR into
   `airports.observed_arrival_rate` when its sample count
   ≥ `MIN_SAMPLES_FOR_PROMOTION` (= 20).

Sample-size threshold for promotion is 20, not 100 as §9.1 once said —
the airport-level fallback in §9.1 has been relaxed to match (any
populated `observed_arrival_rate` is honored, since the writer guards
the gate).

### 9.3 Runway-specific rates

Capacity varies by runway configuration (e.g. CYHZ RWY 05 has different
geometry from RWY 23). Rows in `aar_calculations` are keyed by
`(airport_icao, runway_ident)`, so we can maintain separate rates per direction.

The allocator looks up the current runway via the ROT tracker's most recent
detected configuration (from `detected_runway_config`-style track-based
inference, not ATIS parsing), then uses the matching row's AAR.

### 9.4 Future: wake-pair AAR

Adding `preceding_wake` and `follower_wake` columns to `aar_calculations` lets
us compute per-wake-pair AARs (e.g. "CYYZ 06L with Medium→Heavy sequences
sustains 42/hr"). Not implemented in v1; schema already accommodates it.

## 10. Runway configuration detection

We do **not** parse ATIS text, and we do **not** call vIFF or PERTI for
runway-in-use information. Instead, we infer the current runway configuration
from observed flight tracks using the approach in PERTI's
`090_detected_runway_config.sql`.

Every 15-30 minutes, for each airport:
1. Collect the last 60 minutes of arrivals at that airport from `flights` where
   `aldt IS NOT NULL`.
2. For each arrival, compute the touchdown heading from the last few
   `position_scratch` rows before `aldt`.
3. Bucket by 10° intervals, find the modal runway heading.
4. Match to the nearest `runway_thresholds` row by heading + airport.
5. Store as the current arrival runway. Same for departures using `atot`
   events.

This is self-correcting (recomputes every cycle), works when ATC is not online,
and degrades gracefully during runway changes (lags by up to an hour, then
snaps to the new config as observations accumulate).

## 11. CTOT delivery surfaces

atfm-tools exposes multiple delivery surfaces for its computed CTOTs. Each is
backed by an adapter class that translates the internal `flights` schema into
the target system's wire format.

### 11.1 `/cdm/etfms/restricted` (primary — for CDM EuroScope plugin)

**Target**: CDM plugin 2.27+ with `<customRestricted url=".../cdm/etfms/restricted"/>`
in CDMConfig.xml. Plugin v2.28 (2026-04-18) introduced a nested
`atfcmData` block with a British-spelled field; we emit both old and new.

**Wire format** (bare JSON array, exactly matching CDM's expectations):

```json
[
  {
    "callsign": "ACA123",
    "ctot": "1847",
    "atfcmData": { "mostPenalisingRegulation": "CYHZ-ARR" },
    "mostPenalizingAirspace": "CYHZ-ARR"
  },
  {
    "callsign": "JZA456",
    "ctot": "1849",
    "atfcmData": { "mostPenalisingRegulation": "CYHZ-ARR" },
    "mostPenalizingAirspace": "CYHZ-ARR"
  }
]
```

**Query**: `SELECT callsign, ctot, ctl_element FROM flights WHERE ctot IS NOT
NULL AND phase NOT IN ('ARRIVED', 'WITHDRAWN') AND ctot > now()`.

### 11.2 Other `/cdm/*` endpoints (for full protocol mirror)

See §11.3 for the full endpoint list. Most are **stubbed to return `[]` or
`200 OK`** for v1 — CDM plugin tolerates empty / stub responses gracefully,
and we only need real data on `/cdm/etfms/restricted` for the use case. This
lets users drop-in replace viff-system.network by changing only the base URL
in their `CDMConfig.xml`.

### 11.3 Full CDM protocol surface

```
GET  /cdm/etfms/restricted          → real data (CTOT list)
GET  /cdm/etfms/restrictions?type=DEP → [] (stub)
GET  /cdm/etfms/relevant            → [] (stub)
GET  /cdm/airport                   → real (configured airports)
GET  /cdm/airport/setMaster         → 200 OK (no-op)
GET  /cdm/airport/removeMaster      → 200 OK
GET  /cdm/ifps/cidCheck?callsign=X  → {exists: false} (stub)
GET  /cdm/ifps/depAirport?airport=X → real (flights ground-side at X)
GET  /cdm/ifps/dpi?...              → 200 OK (no-op, write-back deferred)
GET  /cdm/ifps/allStatus            → [] (stub)
GET  /cdm/ifps/allOnTime            → [] (stub)
```

### 11.4 ECFMP plugin API mirror — `/api/v1/plugin`

Mirrors `ECFMP/flow`'s `PluginApiController` response shape:

```json
{
  "events": [],
  "flight_information_regions": [...],
  "flow_measures": [...]
}
```

Lets CDM-plugin-style clients that consume ECFMP's flow-measure feed read
atfm-tools' restrictions as flow measures. Already implemented in v0.2.

### 11.5 FMP admin endpoints

```
GET    /api/v1/airports              → list
GET    /api/v1/airports/{icao}       → one
POST   /api/v1/airports              → create (admin)
PUT    /api/v1/airports/{icao}       → update

GET    /api/v1/airports/{icao}/restrictions
POST   /api/v1/airports/{icao}/restrictions
DELETE /api/v1/airport-restrictions/{id}

GET    /api/v1/event-sources
POST   /api/v1/event-sources

POST   /api/v1/admin/ctot-imports    → upload a CTOT file
GET    /api/v1/admin/ctot-imports    → list recent imports
```

### 11.6 Debug endpoints

```
GET /api/v1/debug/traffic          → snapshot of active flights
GET /api/v1/debug/allocation       → last allocation run's inputs/outputs
GET /api/v1/debug/runway-config    → currently detected runway per airport
GET /api/v1/debug/aar              → current observed AAR per airport per runway
```

## 12. Deployment (WHC shared hosting)

**Host**: WHC Web Hosting Pro, srv19.swhc.ca, 173.209.32.98 port 27.
**Account**: ogzqox66
**Subdomain**: `atfm.momentaryshutter.com` → DocumentRoot
`/home/ogzqox66/atfm-tools/public`
**Database**: MariaDB 10.6, database `ogzqox66_atfm`

PHP version: 8.4 (vendor/ was built requiring >= 8.4). The vhost "inherits"
its PHP, which resolves to the **CloudLinux PHP Selector** for both LiteSpeed
and cron's `/usr/bin/php`. WHC reset that selector to 7.4 on 2026-11-12 and
took the site and every cron job down for 3.7 days. Check and restore with
`selectorctl --user-current --user=ogzqox66` and `--set-user-current=8.4`.
phpMyAdmin's "PHP version" is cpsrvd's own PHP and tells you nothing here.
Composer: pre-installed globally
MySQL client: present

### 12.1 Deploy script

`scripts/deploy-whc.sh` (from v0.1):

```bash
ssh ogzqox66@173.209.32.98 -p 27
cd ~/atfm-tools
git pull
composer install --no-dev --optimize-autoloader
php bin/migrate.php
```

SSH key auth via `~/.ssh/atfm_whc` (set up in v0.2 setup). No password prompts.

### 12.2 Cron schedule

```cron
# Auto-deploy: pull origin/main every minute and run pending migrations.
# Silent on no-op; non-zero exit (and cron mail) on any failure.
* * * * *     cd ~/atfm-tools && bash bin/deploy.sh >> logs/deploy.log 2>&1

# Data collection — 2-min cadence (v0.5.1). The VATSIM feed updates
# every ~15s so 2-min is well within their rate expectations. The
# tighter cadence materially improves ground-phase milestone precision:
# AOBT, ATOT, ALDT, AIBT timestamps are ±2 min instead of ±5, which
# makes AXOT/AXIT measurements meaningful rather than clustered at the
# sampling floor.
*/2 * * * *   cd ~/atfm-tools && php bin/ingest-vatsim.php >> logs/ingest.log 2>&1
*/2 * * * *   cd ~/atfm-tools && php bin/ingest-events.php >> logs/events.log 2>&1
*/2 * * * *   cd ~/atfm-tools && php bin/ingest-imports.php >> logs/imports.log 2>&1

# Mirror vIFF's published ARR constraints (no-op unless VIFF_RESTRICTIONS_ENABLED=true)
*/2 * * * *   cd ~/atfm-tools && php bin/ingest-viff-restrictions.php >> logs/viff.log 2>&1
*/2 * * * *   cd ~/atfm-tools && php bin/ingest-viff-tobt.php >> logs/viff-tobt.log 2>&1

# NAV CANADA NOTAMs -> TopSky AUP / NOTAM feed + RSC files (one CFPS call per FIR)
7,37 * * * *  cd ~/atfm-tools && php bin/ingest-navcanada-notams.php >> logs/navcan-notams.log 2>&1

# Computation — runs after each ingest cycle
*/2 * * * *   cd ~/atfm-tools && php bin/compute-ctots.php >> logs/ctots.log 2>&1

# Daily maintenance
0 4 * * *     cd ~/atfm-tools && php bin/cleanup.php >> logs/cleanup.log 2>&1
```

**Staggering**: all the `*/5` entries start at :00, :05, :10, etc. In practice
they run within ~1 second of each other. MySQL handles the concurrent writes
fine because each script operates on different table subsets. If we see lock
contention we stagger by minute offsets (e.g. ingest-vatsim at :00, :05, :10;
compute-ctots at :01, :06, :11; etc.).

## 13. Configuration reference

All values live in `.env` or `airports` / `airport_restrictions` rows.

### 13.1 .env — global defaults

```
APP_ENV=production
APP_DEBUG=false

DB_HOST=localhost
DB_PORT=3306
DB_DATABASE=ogzqox66_atfm
DB_USERNAME=ogzqox66_atfm
DB_PASSWORD=<secret>

ATFM_ALLOCATOR_CADENCE_MIN=5
ATFM_ROT_BASELINE_MIN=10
ATFM_ROT_CRITICAL_SEC=15

# Defaults for new restrictions if not specified per-row
ATFM_DEFAULT_TIER_MINUTES=120
ATFM_DEFAULT_COMPLIANCE_EARLY_MIN=5
ATFM_DEFAULT_COMPLIANCE_LATE_MIN=5
ATFM_DEFAULT_MIN_DELAY_TO_ISSUE_MIN=5

# Flight lifecycle
ATFM_DEFAULT_ARRIVED_GEOFENCE_NM=5
ATFM_WITHDRAWN_TIMEOUT_HOURS=10

# Observed-rate promotion
ATFM_OBSERVED_AAR_MIN_SAMPLES=100

# Import watching
ATFM_IMPORTS_PATH=/home/ogzqox66/atfm-tools/storage/imports/ctots
```

### 13.2 Seeded airport defaults (from vIFF + ICAO 9971)

| ICAO | Name | base_arr_rate | taxi_out | taxi_in | lat | lon |
|---|---|---|---|---|---|---|
| CYHZ | Halifax Stanfield | 24 | 10 | 6 | 44.8808 | -63.5086 |
| CYOW | Ottawa Macdonald-Cartier | 28 | 12 | 8 | 45.3225 | -75.6692 |
| CYUL | Montreal Pierre Elliott Trudeau | 40 | 15 | 10 | 45.4706 | -73.7408 |
| CYVR | Vancouver International | 50 | 10 | 8 | 49.1939 | -123.1844 |
| CYWG | Winnipeg James Armstrong Richardson | 36 | 8 | 6 | 49.9100 | -97.2399 |
| CYYC | Calgary International | 32 | 10 | 8 | 51.1139 | -114.0203 |
| CYYZ | Toronto Pearson | 66 | 20 | 12 | 43.6772 | -79.6306 |

`base_arrival_rate` values are sourced from vIFF's configured values for the
FMP's CY/CZ admin scope, except CYOW which is set to 28 per operator
preference pending calibration from observed data.

## 14. Security / privacy

- `.env` chmod 600.
- SSH key auth only (no passwords in deploy).
- Database password isolated to the `ogzqox66_atfm` user, not root.
- Public endpoints return only public data (no personal info beyond VATSIM CIDs,
  which are themselves publicly visible in `data.vatsim.net`).
- No VATSIM OAuth integration in v1 (no user accounts). Admin endpoints are
  IP-allowlisted or behind HTTP basic auth (TBD in implementation phase).
- No API key authentication for `/cdm/etfms/restricted` — the data is public by
  nature (derived from public VATSIM feed) and the endpoint is what CDM plugin
  users will point at.

## 15. Future work (deferred items)

Tracked but not in v1:

- **CYWG runway geometry** — needs NAV CANADA threshold data from operator.
- **Jeremy Peterson coordination** for PERTI SWIM partner key, enabling live
  PERTI data ingest and eventual flow-measure push.
- **Wake-pair AAR modelling** — schema ready, algorithm not implemented.
- **FMP dashboard web UI** — currently just debug JSON endpoints; full UI TBD.
- **VATCAN flight plan remarks amendment** — the Slots-Plugin pattern of writing
  `CTP SLOT / HHMM` into flight plan remarks. Requires VATSIM write access which
  we don't have.
- **Multi-FMP coordination** — currently single-admin model. Master/slave airport
  assignment (CDM's setMaster protocol) is stubbed; real implementation later.
- **Fleet-mix-aware AAR** — preceding/follower wake categorization.
- **VATSIM v3 API field inventory** research pass to confirm field names and
  fallback behavior for partial flight plans.
- **ECFMP consumer-side research** to understand their pop-up handling for
  comparison / validation.
- ~~**GRIB wind integration**~~ — shipped v0.5.66, 3-phase model v0.6.42 (climb + cruise + descent). See §7.1.

## 16. Glossary

See [GLOSSARY.md](GLOSSARY.md) for the authoritative term reference covering
ICAO A-CDM, FAA TFMS, Eurocontrol CFMU, ECFMP, PERTI, vIFF, CDM plugin,
VATSIM, and our own internal vocabulary.

## 17. References

- **ICAO Doc 9971** — *Manual on Collaborative Air Traffic Flow Management*,
  3rd Edition, 2018, Part II (Airport Arrival Rate, Appendix II-B) and
  Part III (A-CDM).
- **PERTI** — `vATCSCC/PERTI` on GitHub. Particularly:
  - `adl/procedures/sp_Adl_RefreshFromVatsim_Normalized.sql` (flight_key
    composition)
  - `database/migrations/swim/012_swim_fixm_airports_gates.sql` (FIXM
    column model)
  - `adl/migrations/090_detected_runway_config.sql` (track-based runway
    detection)
  - `database/queries/export_vatsim_adl_schema.sql`
- **ECFMP/flow** — `ECFMP/flow` on GitHub, particularly `routes/api.php` and
  `app/Http/Resources/FlowMeasureResource.php`.
- **CDM Plugin** — `rpuig2001/CDM` on GitHub. `CDMSingle.cpp` has the
  `customRestrictedUrl` logic at ~line 9211 and `getEcfmpData` at ~line 7210.
- **cyhz-rot-collector** — `skyelaird/cyhz-rot-collector`. State machine
  reference for ROT detection.
- **VATCAN Slots-Plugin** — `VATSIMCanada/Slots-Plugin`. Source of the
  `bookings.vatcan.ca/api/event/{code}` endpoint and the event_code model.
- **vIFF / cdm.vatsimspain.es** — Roger Puig's VATSIM flow management system,
  source of our initial capacity values for the 7 Canadian airports.
