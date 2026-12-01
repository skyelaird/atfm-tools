#!/usr/bin/env python3
"""
es-debrief.py — controller-side post-session debrief from a EuroScope log.

A EuroScope session log (Scenario/EuroScopeYYYYMMDD.txt) carries what the
public VATSIM feed does not: 5-second positions for everything in range, every
flight plan the client received, and every track start / handoff / drop.
From that and the sector file this script measures, for one airport and one
time window:

  - movements per 15 min, runway in use, against the declared rate
  - what each terminal position actually owned (airborne), per 15 min
  - the same traffic re-split as the sector file designs it (counterfactual)
  - spacing between landings (time, and follower distance at touchdown)
  - departures released vs the next arrival's distance from the threshold
  - time and track miles from 40 NM to touchdown; orbits/holds; go-arounds
  - airborne pairs inside 3 NM and 1000 ft, with who owned each aircraft

Output: one self-contained HTML page (no external assets). For internal
training/QA use: it names pilots' callsigns. The VATSIM login token every log
contains is never read into the report.

Usage:
  bin/es-debrief.py --log EuroScope20261201.txt --airport CYHZ \
      --start 2026-12-01T00:00Z --end 2026-12-01T02:00Z \
      --sct CZQQ-...sct --ese CZQQ-...ese \
      --sectors CYHZ_APP,CYHZ_FI_APP --declared 22/22 \
      --metar "CYHZ 010000Z ..." --out debrief.html

Stdlib only. Altitudes are pilot-client true altitudes; speeds are ground
speeds; controller instructions are not in the log.
"""
import argparse, bisect, html, json, math, os, re, statistics, sys
from datetime import datetime, timedelta, timezone

UTC = timezone.utc
NM_PER_DEG = 60.0


# ── geometry ─────────────────────────────────────────────────────────────────
def nm(lat1, lon1, lat2, lon2):
    return math.hypot((lat1 - lat2) * NM_PER_DEG,
                      (lon1 - lon2) * NM_PER_DEG * math.cos(math.radians((lat1 + lat2) / 2)))

def bearing(lat1, lon1, lat2, lon2):
    y = (lon2 - lon1) * math.cos(math.radians((lat1 + lat2) / 2))
    x = lat2 - lat1
    return (math.degrees(math.atan2(y, x)) + 360) % 360

def along(thr, lat, lon):
    """Signed distance along the runway from its threshold: negative on the
    approach side (NM to go), positive past the threshold."""
    d = nm(thr['lat'], thr['lon'], lat, lon)
    if d < 1e-6: return 0.0
    return d * math.cos(math.radians(bearing(thr['lat'], thr['lon'], lat, lon) - thr['trk']))

def on_final(thr, q, maxlat=1.5, maxhdg=40):
    """NM to the threshold if established on the extended centreline, else None."""
    d = nm(thr['lat'], thr['lon'], q[1], q[2])
    ang = math.radians(bearing(thr['lat'], thr['lon'], q[1], q[2]) - thr['trk'])
    alg, lat = d * math.cos(ang), abs(d * math.sin(ang))
    if alg >= 0 or lat > maxlat or angdiff(pbh_heading(q[5]), thr['trk']) > maxhdg: return None
    return -alg

def angdiff(a, b):
    return abs((a - b + 180) % 360 - 180)

def in_poly(lat, lon, poly):
    c = False
    for i in range(len(poly)):
        y1, x1 = poly[i]; y2, x2 = poly[i - 1]
        if (y1 > lat) != (y2 > lat) and lon < (x2 - x1) * (lat - y1) / (y2 - y1) + x1:
            c = not c
    return c

def dms(s):
    s = s.strip(); h = s[0]
    d, m, sec = s[1:].split('.', 2)
    v = int(d) + int(m) / 60 + float(sec) / 3600
    return -v if h in 'SW' else v

def pbh_heading(pbh):
    return (((pbh & 0xffffffff) >> 2) & 0x3ff) * 360 / 1024


# ── sector file ──────────────────────────────────────────────────────────────
def load_runways(sct, icao):
    out = {}
    lines = open(sct, encoding='latin-1').read().split('\n')
    on = False
    for l in lines:
        if l.startswith('['):
            on = l.strip().upper() == '[RUNWAY]'; continue
        if not on or not l.strip() or l.startswith(';'): continue
        p = l.split()
        if len(p) >= 9 and p[8].upper() == icao:
            a, b = p[0], p[1]
            la1, lo1, la2, lo2 = dms(p[4]), dms(p[5]), dms(p[6]), dms(p[7])
            out[a] = dict(lat=la1, lon=lo1, trk=bearing(la1, lo1, la2, lo2))
            out[b] = dict(lat=la2, lon=lo2, trk=bearing(la2, lo2, la1, lo1))
    return out

def load_ese(ese, sector_keys):
    L = open(ese, encoding='latin-1').read().split('\n')
    positions = {}   # callsign -> dict(freq, id)
    sec_lines = {}
    sectors = []
    section = None
    for i, l in enumerate(L):
        if l.startswith('['):
            section = l.strip(); continue
        if section == '[POSITIONS]' and l.strip() and not l.startswith(';'):
            p = l.split(':')
            if len(p) > 4:
                positions[p[0]] = dict(name=p[1], freq=p[2], id=p[3])
        if l.startswith('SECTORLINE:'):
            k = l.split(':')[1].strip(); pts = []; j = i + 1
            while j < len(L) and L[j].startswith(('COORD', 'DISPLAY')):
                if L[j].startswith('COORD'):
                    _, a, b = L[j].strip().split(':')[:3]; pts.append((dms(a), dms(b)))
                j += 1
            sec_lines[k] = pts
    for i, l in enumerate(L):
        if not l.startswith('SECTOR:'): continue
        p = l.split(':')
        name = p[1]
        key = next((k for k in sector_keys if re.search(r'(^|[^A-Z_])' + re.escape(k) + r'([^A-Z_]|$)', name.replace('·', '|').replace('\xb7', '|'))), None)
        if not key: continue
        s = dict(key=key, name=name, floor=int(p[2]), ceil=int(p[3]),
                 owner=[], border=[], arr=[], dep=[])
        j = i + 1
        while j < len(L) and L[j].strip() and not L[j].startswith('SECTOR'):
            q = L[j].strip().split(':')
            if q[0] == 'OWNER': s['owner'] = q[1:]
            elif q[0] == 'BORDER': s['border'] = q[1:]
            elif q[0] == 'ARRAPT': s['arr'] = q[1:]
            elif q[0] == 'DEPAPT': s['dep'] = q[1:]
            j += 1
        s['poly'] = chain([sec_lines[b] for b in s['border'] if b in sec_lines])
        sectors.append(s)
    return positions, sectors

def chain(segs):
    if not segs: return []
    poly = list(segs[0]); used = {0}
    while len(used) < len(segs):
        end = poly[-1]; hit = False
        for i, s in enumerate(segs):
            if i in used: continue
            if math.dist(s[0], end) < 1e-4: poly += s[1:]; used.add(i); hit = True; break
            if math.dist(s[-1], end) < 1e-4: poly += s[::-1][1:]; used.add(i); hit = True; break
        if not hit: break
    return poly


def wake_of(field):
    q = field.split('/')
    if len(q) > 1 and q[1][:1] in 'LMHJ': return q[1][:1]
    return 'M'

# Radar wake minima on approach (NM), leader -> follower; otherwise 3 NM.
WAKE_NM = {('J', 'H'): 6, ('J', 'M'): 7, ('J', 'L'): 8, ('H', 'H'): 4, ('H', 'M'): 5, ('H', 'L'): 6, ('M', 'L'): 4}

# ── log ──────────────────────────────────────────────────────────────────────
TS = re.compile(r'^\[(\d\d):(\d\d):(\d\d) ')

def parse_log(path):
    """Returns (tracks, fps, owner_events, online) with times as (dayoffset, sec)."""
    tracks, fps, ev, online = {}, {}, [], {}
    prev = None; off = 0; cur = None
    with open(path, encoding='latin-1') as fh:
        for line in fh:
            m = TS.match(line)
            if m:
                h, mi, s = map(int, m.groups()); sec = h * 3600 + mi * 60 + s
                if prev is not None and sec < prev - 3600: off += 1
                prev = sec; cur = off * 86400 + sec; continue
            if cur is None: continue
            c = line[:1]
            if c == '@' and line.startswith(('@N:', '@S:', '@Y:')):
                p = line.rstrip('\n').split(':')
                if len(p) < 10: continue
                try:
                    tracks.setdefault(p[1], []).append(
                        (cur, float(p[4]), float(p[5]), int(float(p[6])), int(p[7]), int(p[8]), p[2]))
                except ValueError:
                    pass
            elif line.startswith('$FP'):
                p = line.rstrip('\n').split(':')
                if len(p) >= 17:
                    fps[p[0][3:]] = dict(rules=p[2], type=p[3].split('/')[0], wake=wake_of(p[3]), adep=p[5], eobt=p[6],
                                         alt=p[8], ades=p[9], route=':'.join(p[16:]))
            elif line.startswith('$CQ') and ':@94835:' in line:
                p = line.strip().split(':')
                if len(p) > 3 and p[2] in ('IT', 'HT', 'DR'):
                    ev.append((cur, p[2], p[0][3:], p[3]))
            elif c == '%':
                p = line[1:].split(':')
                if len(p) > 2 and p[1].isdigit() and p[1] != '99998':
                    o = online.setdefault(p[0], dict(freq='1%s.%s' % (p[1][:2], p[1][2:]), first=cur, last=cur))
                    o['last'] = cur
    return tracks, fps, ev, online


# ── analysis ─────────────────────────────────────────────────────────────────
class Ctx: pass

def build(args):
    X = Ctx()
    X.icao = args.airport.upper()
    tracks, fps, ev, online = parse_log(args.log)
    # anchor log-relative seconds to UTC: pick the day so the window sits in the log
    start = datetime.fromisoformat(args.start.replace('Z', '+00:00'))
    end = datetime.fromisoformat(args.end.replace('Z', '+00:00'))
    span = (min(t[0][0] for t in tracks.values()), max(t[-1][0] for t in tracks.values()))
    base = None
    for d in (0, 1, 2):
        b = datetime(start.year, start.month, start.day, tzinfo=UTC) - timedelta(days=d)
        if span[0] <= (start - b).total_seconds() <= span[1]: base = b; break
    if base is None: sys.exit('window is outside the log')
    T = lambda s: base + timedelta(seconds=s)
    X.tracks = {cs: [(T(s[0]),) + s[1:] for s in tr] for cs, tr in tracks.items()}
    X.tt = {cs: [s[0] for s in tr] for cs, tr in X.tracks.items()}
    X.fps = fps
    X.ev = sorted((T(e[0]),) + e[1:] for e in ev)
    X.online = {cs: dict(o, first=T(o['first']), last=T(o['last'])) for cs, o in online.items()}
    X.start, X.end = start, end
    X.rwys = load_runways(args.sct, X.icao)
    if not X.rwys: sys.exit('no runways for %s in %s' % (X.icao, args.sct))
    X.arp = (statistics.mean(r['lat'] for r in X.rwys.values()), statistics.mean(r['lon'] for r in X.rwys.values()))
    if args.elev is not None:
        X.elev = args.elev
    else:   # field elevation from the log: median altitude of stationary aircraft at the field
        gnd = [q[3] for tr in X.tracks.values() for q in tr if q[4] < 5 and nm(q[1], q[2], *X.arp) < 2]
        X.elev = int(statistics.median(gnd)) if len(gnd) > 20 else 0
    X.positions, X.sectors = load_ese(args.ese, [s.strip() for s in args.sectors.split(',') if s.strip()])
    # log position callsign -> ESE position (exact callsign, else frequency)
    X.posmap = {}
    for cs, o in X.online.items():
        if not cs.startswith(X.icao): continue
        if cs in X.positions: X.posmap[cs] = cs; continue
        cands = [p for p, d in X.positions.items() if d['freq'] == o['freq'] and p.startswith(X.icao)]
        if len(cands) == 1: X.posmap[cs] = cands[0]
    # Positions analysed: the airport's own _APP (terminal), _DEP (departure) and
    # _ARR (arrival) callsigns online during the window, plus any named in --positions.
    extra = [c.strip() for c in (args.positions or '').split(',') if c.strip()]
    def overlaps(cs):
        o = X.online.get(cs); return o and o['first'] <= end and o['last'] >= start
    X.role = {}
    for cs in X.online:
        r = role_of(cs)
        if (cs.startswith(X.icao + '_') and r) or cs in extra:
            if overlaps(cs): X.role[cs] = r or 'APP'
    order = {'APP': 0, 'DEP': 1, 'ARR': 2}
    X.term = sorted(X.role, key=lambda c: (order[X.role[c]], c))
    if not X.term:
        print('note: no %s_APP/_DEP/_ARR position online in the window; use --positions' % X.icao, file=sys.stderr)
    # ownership timelines
    X.tl = {}
    for t, typ, frm, cs in X.ev:
        X.tl.setdefault(cs, []).append((t, None if typ == 'DR' else frm))
    X.east_to = args.east_to if args.east_to in X.term else None
    X.east_brg = tuple(float(v) for v in args.east_brg.split('-')) if args.east_brg else (0, 180)
    X.step = timedelta(seconds=15)
    X.grid = [start + i * X.step for i in range(int((end - start) / X.step))]
    events(X); loads(X); spacing(X); terminal(X); proximity(X)
    X.declared = args.declared
    X.metar = args.metar or []
    return X

def role_of(cs):
    for r in ('APP', 'DEP', 'ARR'):
        if cs.endswith('_' + r): return r
    return None

def owner(X, cs, t):
    o = None
    for tt, w in X.tl.get(cs, []):
        if tt <= t: o = w
        else: break
    return o

def at(X, cs, t, maxgap=60):
    i = bisect.bisect_right(X.tt[cs], t) - 1
    if i < 0: return None
    lo = X.tracks[cs][i]
    return lo if (t - lo[0]).total_seconds() <= maxgap else None

def kind(X, cs):
    f = X.fps.get(cs, {})
    return 'A' if f.get('ades') == X.icao else ('D' if f.get('adep') == X.icao else 'O')

def rwy_for(X, lat, lon, trk, landing):
    best = None
    for r, d in X.rwys.items():
        diff = angdiff(trk, d['trk'])
        dist = nm(lat, lon, d['lat'], d['lon'])
        score = diff + dist * 5
        if best is None or score < best[0]: best = (score, r)
    return best[1]

def events(X):
    X.arr, X.dep, X.goaround = [], [], []
    for cs, tr in X.tracks.items():
        k = kind(X, cs)
        if k == 'A':
            land = None
            for a, b in zip(tr, tr[1:]):
                if a[4] >= 50 and b[4] < 50 and nm(b[1], b[2], *X.arp) < 3 and (b[0] - a[0]).total_seconds() <= 30: land = (a, b)
            if land:
                a = land[0]
                rwy = rwy_for(X, a[1], a[2], pbh_heading(a[5]), True); thr = X.rwys[rwy]
                # threshold crossing, interpolated, on the final approach to that runway
                tx = None
                idx = tr.index(a)
                for k in range(idx, max(0, idx - 200), -1):
                    p0, p1 = tr[k - 1], tr[k]
                    s0, s1 = along(thr, p0[1], p0[2]), along(thr, p1[1], p1[2])
                    if s0 < 0 <= s1 and nm(p1[1], p1[2], thr['lat'], thr['lon']) < 1.5:
                        f = -s0 / (s1 - s0) if s1 != s0 else 0
                        tx = p0[0] + (p1[0] - p0[0]) * f; break
                tx = tx or a[0]
                if X.start <= tx < X.end:
                    X.arr.append(dict(cs=cs, t=tx, rwy=rwy, type=X.fps[cs]['type'], frm=X.fps[cs]['adep']))
            # go-around: low and close, then climbing away before landing
            low = None
            for s in tr:
                if not (X.start - timedelta(minutes=30) <= s[0] < X.end): continue
                agl = s[3] - X.elev; d = nm(s[1], s[2], *X.arp)
                if s[4] >= 50 and agl < 1000 and d < 6: low = s
                elif low and s[4] >= 50 and agl > 1800 and d < 12 and (s[0] - low[0]).total_seconds() < 400:
                    X.goaround.append(dict(cs=cs, t=low[0], low=low[3] - X.elev)); low = None
        elif k == 'D':
            for a, b in zip(tr, tr[1:]):
                if a[4] < 50 and b[4] >= 50 and nm(a[1], a[2], *X.arp) < 3 and (b[0] - a[0]).total_seconds() <= 30:
                    if X.start <= b[0] < X.end:
                        mv = next((s[0] for s in tr if s[4] > 0 and nm(s[1], s[2], *X.arp) < 3), None)
                        roll = next((q[0] for q in reversed(tr) if q[0] <= a[0] and q[4] <= 5
                                     and (b[0] - q[0]).total_seconds() <= 90), a[0])
                        X.dep.append(dict(cs=cs, t=b[0], roll=roll, rwy=rwy_for(X, b[1], b[2], pbh_heading(b[5]), False),
                                          type=X.fps[cs]['type'], to=X.fps[cs]['ades'],
                                          axot=(b[0] - mv).total_seconds() / 60 if mv and mv < b[0] else None))
                    break
    X.arr.sort(key=lambda d: d['t']); X.dep.sort(key=lambda d: d['t'])
    X.bins = [X.start + timedelta(minutes=15 * i) for i in range(int((X.end - X.start) / timedelta(minutes=15)))]

def sector_hit(X, s, cs, smp):
    if not (s['floor'] <= smp[3] <= s['ceil']): return False
    f = X.fps.get(cs, {})
    if s['arr'] or s['dep']:
        if not ((s['arr'] and f.get('ades') in s['arr']) or (s['dep'] and f.get('adep') in s['dep'])): return False
    return in_poly(smp[1], smp[2], s['poly'])

def design_owner(X, cs, smp, t):
    """Owner under the sector file's design: most specific containing sector,
    first online position in its OWNER list."""
    on_ids = {X.positions[X.posmap[p]]['id']: p for p in X.term
              if p in X.posmap and X.online[p]['first'] <= t <= X.online[p]['last']}
    hits = [s for s in X.sectors if sector_hit(X, s, cs, smp)]
    hits.sort(key=lambda s: (not (s['arr'] or s['dep']), s['ceil'] - s['floor']))
    for s in hits:
        for oid in s['owner']:
            if oid in on_ids: return on_ids[oid]
    return None

def loads(X):
    X.own = {p: {} for p in X.term}
    X.des = {p: {} for p in X.term}
    X.geo = {s['key']: {} for s in X.sectors}
    X.handoffs_design = 0
    X.var = {p: {} for p in X.term} if X.east_to else None
    X.handoffs_var = 0; X.east = set()
    if X.east_to:
        lo, hi = X.east_brg
        for cs in X.tracks:
            if kind(X, cs) != 'A': continue
            for g in X.grid:
                if owner(X, cs, g) in X.term:
                    q = at(X, cs, g)
                    if q:
                        b = bearing(X.arp[0], X.arp[1], q[1], q[2])
                        if (lo <= b < hi) if lo < hi else (b >= lo or b < hi): X.east.add(cs)
                    break
    for cs in X.tracks:
        pv = None
        prev = None
        for g in X.grid:
            smp = at(X, cs, g)
            air = smp and smp[4] >= 50
            if air:
                for s in X.sectors:
                    if sector_hit(X, s, cs, smp): X.geo[s['key']].setdefault(g, set()).add(cs)
            o = owner(X, cs, g)
            if o in X.own and air:
                X.own[o].setdefault(g, set()).add(cs)
                d = design_owner(X, cs, smp, g) or o
                X.des[d].setdefault(g, set()).add(cs)
                if prev and d != prev: X.handoffs_design += 1
                prev = d
                if X.var is not None:
                    v = X.east_to if (cs in X.east and X.online[X.east_to]['first'] <= g <= X.online[X.east_to]['last']) else d
                    X.var[v].setdefault(g, set()).add(cs)
                    if pv and v != pv: X.handoffs_var += 1
                    pv = v
            elif not air:
                prev = None; pv = None

def spacing(X):
    X.spacing = []
    by = {}
    for a in X.arr: by.setdefault(a['rwy'], []).append(a)
    for r, lst in by.items():
        thr = X.rwys[r]
        for lead, fol in zip(lst, lst[1:]):
            s = at(X, fol['cs'], lead['t'], 30)
            d = on_final(thr, s) if s else None
            lw, fw = X.fps[lead['cs']]['wake'], X.fps[fol['cs']]['wake']
            X.spacing.append(dict(lead=lead['cs'], fol=fol['cs'], rwy=r, t=lead['t'],
                                  dt=(fol['t'] - lead['t']).total_seconds(), nm=d,
                                  lt=lead['type'] + '/' + lw, ft=fol['type'] + '/' + fw,
                                  req=WAKE_NM.get((lw, fw), 3)))
    X.release = []
    for d in X.dep:
        thr = X.rwys.get(d['rwy'])
        nxt = next((a for a in X.arr if a['t'] > d['roll'] and a['rwy'] == d['rwy']), None)
        prv = max((a for a in X.arr if a['t'] <= d['roll'] and a['rwy'] == d['rwy']), key=lambda a: a['t'], default=None)
        s = at(X, nxt['cs'], d['roll'], 30) if nxt else None
        # only count it as "next" if it had not yet crossed the threshold
        while nxt and s and thr and along(thr, s[1], s[2]) >= 0:
            nxt = next((a for a in X.arr if a['t'] > nxt['t'] and a['rwy'] == d['rwy']), None)
            s = at(X, nxt['cs'], d['roll'], 30) if nxt else None
        X.release.append(dict(cs=d['cs'], t=d['roll'], rwy=d['rwy'],
                              next=nxt['cs'] if nxt else None,
                              nm=(on_final(thr, s, 3, 90) if s and thr else None),
                              since=(d['roll'] - prv['t']).total_seconds() if prv else None))

def terminal(X):
    X.term40 = []; X.holds = []
    for a in X.arr:
        tr = [s for s in X.tracks[a['cs']] if s[0] <= a['t']]
        thr = X.rwys[a['rwy']]
        i40 = next((i for i in range(len(tr) - 1, 0, -1) if nm(tr[i - 1][1], tr[i - 1][2], thr['lat'], thr['lon']) > 40
                    and nm(tr[i][1], tr[i][2], thr['lat'], thr['lon']) <= 40), None)
        if i40 is not None:
            seg = tr[i40:]
            flown = sum(nm(p[1], p[2], q[1], q[2]) for p, q in zip(seg, seg[1:]))
            direct = nm(seg[0][1], seg[0][2], thr['lat'], thr['lon'])
            X.term40.append(dict(cs=a['cs'], mins=(a['t'] - seg[0][0]).total_seconds() / 60,
                                 flown=flown, extra=flown - direct, gs40=seg[0][4]))
        # orbits: >= 330 deg of net turn within 6 min, more than 8 NM out
        win = [q for q in tr if q[4] >= 50 and nm(q[1], q[2], thr['lat'], thr['lon']) > 8
               and q[0] >= X.start - timedelta(minutes=45)]
        pts, hd = [], []
        for q in win:
            if pts and nm(pts[-1][1], pts[-1][2], q[1], q[2]) < 0.1: continue
            if pts: hd.append(bearing(pts[-1][1], pts[-1][2], q[1], q[2]))
            pts.append(q)
        cum = [0.0]
        for h1, h2 in zip(hd, hd[1:]):
            cum.append(cum[-1] + ((h2 - h1 + 540) % 360 - 180))
        i0 = 0
        while i0 < len(cum):
            hit = None
            for j0 in range(i0 + 1, len(cum)):
                if (pts[j0][0] - pts[i0][0]).total_seconds() > 360: break
                if abs(cum[j0] - cum[i0]) >= 330: hit = j0; break
            if hit is None: i0 += 1; continue
            q = pts[i0]
            X.holds.append(dict(cs=a['cs'], t=q[0], alt=q[3], d=nm(q[1], q[2], thr['lat'], thr['lon']),
                                mins=(pts[hit][0] - q[0]).total_seconds() / 60))
            i0 = hit + 1

def proximity(X, step=5, vmin=800):
    X.prox = {}
    t = X.start
    while t < X.end:
        live = []
        for cs in X.tracks:
            q = at(X, cs, t, 12)
            if q and q[4] >= 50 and q[3] - X.elev > 1000 and nm(q[1], q[2], *X.arp) < 45:
                live.append((cs, q))
        for i in range(len(live)):
            for j in range(i + 1, len(live)):
                (c1, a), (c2, b) = live[i], live[j]
                d = nm(a[1], a[2], b[1], b[2]); v = abs(a[3] - b[3])
                if d < 3 and v < vmin:
                    key = tuple(sorted((c1, c2)))
                    rec = X.prox.get(key)
                    if rec is None or d < rec['nm']:
                        X.prox[key] = dict(pair=key, t=t, nm=d, ft=v, alt=(a[3] + b[3]) // 2,
                                           lat=(a[1] + b[1]) / 2, lon=(a[2] + b[2]) / 2,
                                           kinds=''.join(sorted(kind(X, c) for c in key)),
                                           owners=tuple(owner(X, c, t) for c in key),
                                           first=rec['first'] if rec else t)
        t += timedelta(seconds=step)


# ── report ───────────────────────────────────────────────────────────────────
def esc(s): return html.escape(str(s))
def hhmm(t): return t.strftime('%H%M')
def med(xs):
    xs = [x for x in xs if x is not None]
    return statistics.median(xs) if xs else None

def bin_stats(X, series):
    out = []
    for b in X.bins:
        gs = [g for g in X.grid if b <= g < b + timedelta(minutes=15)]
        n = [len(series.get(g, ())) for g in gs]
        u = set().union(*[series.get(g, set()) for g in gs]) if gs else set()
        out.append(dict(t=b, uniq=len(u), peak=max(n) if n else 0, avg=sum(n) / len(n) if n else 0,
                        mix=''.join(sorted(kind(X, c) for c in u))))
    return out

def svg_bars(X, rate_per_15):
    arr = [sum(1 for a in X.arr if b <= a['t'] < b + timedelta(minutes=15)) for b in X.bins]
    dep = [sum(1 for d in X.dep if b <= d['t'] < b + timedelta(minutes=15)) for b in X.bins]
    W, H, L, B, T = 640, 220, 34, 26, 12
    ymax = max(max(arr + dep + [1]), math.ceil(rate_per_15 or 0)) + 1
    pw = (W - L - 8) / len(X.bins); bw = min(22, (pw - 10) / 2)
    y = lambda v: H - B - (H - B - T) * v / ymax
    o = ['<svg viewBox="0 0 %d %d" class="chart" role="img" aria-label="Movements per 15 minutes">' % (W, H)]
    for v in range(0, ymax + 1, max(1, ymax // 4)):
        o.append('<line x1="%d" x2="%d" y1="%.1f" y2="%.1f" class="grid"/><text x="%d" y="%.1f" class="tick" text-anchor="end">%d</text>' % (L, W - 8, y(v), y(v), L - 6, y(v) + 4, v))
    for i, b in enumerate(X.bins):
        x0 = L + i * pw + (pw - 2 * bw - 2) / 2
        for k, (v, cls, lab) in enumerate(((arr[i], 's1', 'arrivals'), (dep[i], 's2', 'departures'))):
            if v:
                x = x0 + k * (bw + 2); h = (H - B - T) * v / ymax
                o.append('<path class="%s bar" d="M%.1f,%.1f v%.1f q0,-4 4,-4 h%.1f q4,0 4,4 v%.1f z" data-tip="%s–%s: %d %s"/>' % (
                    cls, x, H - B, -(h - 4), bw - 8, h - 4, hhmm(b), hhmm(b + timedelta(minutes=15)), v, lab))
        o.append('<text x="%.1f" y="%d" class="tick" text-anchor="middle">%s</text>' % (L + i * pw + pw / 2, H - 8, hhmm(b)))
    if rate_per_15:
        o.append('<line x1="%d" x2="%d" y1="%.1f" y2="%.1f" class="ref"/><text x="%d" y="%.1f" class="tick" text-anchor="end">declared %.1f / 15 min each way</text>' % (
            L, W - 8, y(rate_per_15), y(rate_per_15), W - 10, y(rate_per_15) - 5, rate_per_15))
    o.append('<line x1="%d" x2="%d" y1="%d" y2="%d" class="axis"/></svg>' % (L, W - 8, H - B, H - B))
    return '\n'.join(o)

def svg_lines(X, series_by_name, title):
    W, H, L, B, T = 640, 220, 34, 26, 12
    names = list(series_by_name)
    vals = {n: [len(series_by_name[n].get(g, ())) for g in X.grid] for n in names}
    ymax = max([max(v) for v in vals.values()] + [1]) + 1
    x = lambda i: L + (W - L - 96) * i / max(1, len(X.grid) - 1)
    y = lambda v: H - B - (H - B - T) * v / ymax
    o = ['<svg viewBox="0 0 %d %d" class="chart lines" role="img" aria-label="%s" data-grid=\'%s\' data-series=\'%s\'>' % (
        W, H, esc(title), json.dumps([hhmm(g) + ':%02d' % g.second for g in X.grid]),
        esc(json.dumps({n: vals[n] for n in names})))]
    for v in range(0, ymax + 1, max(1, ymax // 4)):
        o.append('<line x1="%d" x2="%d" y1="%.1f" y2="%.1f" class="grid"/><text x="%d" y="%.1f" class="tick" text-anchor="end">%d</text>' % (L, W - 96, y(v), y(v), L - 6, y(v) + 4, v))
    for i, b in enumerate(X.bins):
        gi = X.grid.index(b) if b in X.grid else 0
        o.append('<text x="%.1f" y="%d" class="tick" text-anchor="middle">%s</text>' % (x(gi), H - 8, hhmm(b)))
    ly = sorted(((y(vals[n][-1]) + 4, n) for n in names))
    for i in range(1, len(ly)):
        if ly[i][0] - ly[i - 1][0] < 13: ly[i] = (ly[i - 1][0] + 13, ly[i][1])
    for k, n in enumerate(names):
        pts = ' '.join('%.1f,%.1f' % (x(i), y(v)) for i, v in enumerate(vals[n]))
        o.append('<polyline class="ln s%d" points="%s"/>' % (k + 1, pts))
    for yy, n in ly:
        o.append('<text x="%d" y="%.1f" class="dl">%s</text>' % (W - 90, yy, esc(n)))
    o.append('<line x1="%d" x2="%d" y1="%d" y2="%d" class="axis"/><line class="xh" x1="0" x2="0" y1="%d" y2="%d" style="display:none"/></svg>' % (L, W - 96, H - B, H - B, T, H - B))
    return '\n'.join(o)

def track_segments(X, R=45, step=15):
    """Airborne CYHZ arrival and departure tracks inside R NM during the window."""
    segs = []
    for a in X.arr:
        pts = [q for q in X.tracks[a['cs']] if X.start <= q[0] <= a['t'] and q[4] >= 50 and nm(q[1], q[2], *X.arp) <= R]
        segs.append(('A', a['cs'], a['rwy'], X.fps[a['cs']]['type'], pts))
    for d in X.dep:
        pts = [q for q in X.tracks[d['cs']] if max(X.start, d['roll']) <= q[0] <= min(X.end, d['t'] + timedelta(minutes=30))
               and q[4] >= 30 and nm(q[1], q[2], *X.arp) <= R]
        segs.append(('D', d['cs'], d['rwy'], X.fps[d['cs']]['type'], pts))
    out = []
    for k, cs, rwy, typ, pts in segs:
        thin = []
        for q in pts:
            if not thin or (q[0] - thin[-1][0]).total_seconds() >= step: thin.append(q)
        if pts and thin[-1] is not pts[-1]: thin.append(pts[-1])
        if len(thin) > 1: out.append((k, cs, rwy, typ, thin))
    return out

def recips(X):
    seen, pairs = set(), []
    for r in X.rwys:
        m = re.match(r'(\d+)([LRC]?)', r)
        if not m: continue
        n = int(m.group(1)); o = (n + 18 - 1) % 36 + 1
        side = {'L': 'R', 'R': 'L'}.get(m.group(2), m.group(2))
        q = '%02d%s' % (o, side)
        if q in X.rwys and frozenset((r, q)) not in seen:
            seen.add(frozenset((r, q))); pairs.append((r, q))
    return pairs

def svg_xy(X, segs, prox, R=45):
    W = 600; c = W / 2; k = (W / 2 - 22) / R
    lat0, lon0 = X.arp; cl = math.cos(math.radians(lat0))
    P = lambda la, lo: (c + (lo - lon0) * 60 * cl * k, c - (la - lat0) * 60 * k)
    o = ['<svg viewBox="0 0 %d %d" class="chart trk" role="img" aria-label="Plan view of arrival and departure tracks">' % (W, W)]
    for r_ in (10, 20, 30, 40):
        o.append('<circle cx="%.1f" cy="%.1f" r="%.1f" class="ring"/><text x="%.1f" y="%.1f" class="tick">%d NM</text>' % (c, c, r_ * k, c + 3, c - r_ * k - 3, r_))
    done = set()
    for sct in X.sectors:
        key = tuple(sct['poly'][:3])
        if key in done or not sct['poly']: continue
        done.add(key)
        o.append('<path class="sector" d="M%s z"/>' % ' L'.join('%.1f,%.1f' % P(la, lo) for la, lo in sct['poly']))
    for a_, b_ in recips(X):
        (x1, y1), (x2, y2) = P(X.rwys[a_]['lat'], X.rwys[a_]['lon']), P(X.rwys[b_]['lat'], X.rwys[b_]['lon'])
        o.append('<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" class="rwy"/>' % (x1, y1, x2, y2))
    for kd, cs, rwy, typ, pts in segs:
        d = 'M' + ' L'.join('%.1f,%.1f' % P(q[1], q[2]) for q in pts)
        tip = '%s %s · %s %s · %s–%sZ' % (cs, typ, 'arr' if kd == 'A' else 'dep', rwy, pts[0][0].strftime('%H%M'), pts[-1][0].strftime('%H%M'))
        o.append('<g class="tr %s" data-tip="%s"><path class="hit" d="%s"/><path class="ln %s" d="%s"/></g>' % (
            'ta' if kd == 'A' else 'td', esc(tip), d, 's1' if kd == 'A' else 's2', d))
    for i, r in enumerate(prox, 1):
        x, y = P(r['lat'], r['lon'])
        o.append('<g data-tip="%s"><circle cx="%.1f" cy="%.1f" r="7" class="px"/><text x="%.1f" y="%.1f" class="pxl">%d</text></g>' % (
            esc('#%d %s / %s · %.1f NM, %d ft' % (i, r['pair'][0], r['pair'][1], r['nm'], r['ft'])), x, y, x + 9, y - 8, i))
    o.append('<text x="%.1f" y="16" class="tick" text-anchor="middle">N ↑</text></svg>' % c)
    return '\n'.join(o)

def svg_xz(X, segs, prox, R=45):
    W, H, L, B, T, Rm = 640, 316, 46, 44, 12, 14
    top = max([q[3] for _, _, _, _, pts in segs for q in pts] + [10000])
    top = int(math.ceil(top / 5000.0) * 5000)
    x = lambda d: W - Rm - (W - L - Rm) * min(d, R) / R
    y = lambda a: H - B - (H - B - T) * max(a, 0) / top
    o = ['<svg viewBox="0 0 %d %d" class="chart trk" role="img" aria-label="Profile view: altitude against distance from the threshold">' % (W, H)]
    for a in range(0, top + 1, 5000):
        o.append('<line x1="%d" x2="%d" y1="%.1f" y2="%.1f" class="grid"/><text x="%d" y="%.1f" class="tick" text-anchor="end">%s</text>' % (
            L, W - Rm, y(a), y(a), L - 6, y(a) + 4, '{:,}'.format(a)))
    for d in range(0, R + 1, 10):
        o.append('<text x="%.1f" y="%d" class="tick" text-anchor="middle">%d</text>' % (x(d), H - B + 16, d))
    o.append('<text x="%.1f" y="%d" class="tick" text-anchor="middle">← NM from the runway threshold</text>' % ((L + W - Rm) / 2, H - 6))
    gs_end = min(R, (top - X.elev) / 318.0)
    o.append('<line x1="%.1f" y1="%.1f" x2="%.1f" y2="%.1f" class="ref"/><text x="%.1f" y="%.1f" class="tick" text-anchor="end">3° glidepath</text>' % (
        x(0), y(X.elev), x(gs_end), y(X.elev + gs_end * 318), x(gs_end) + 70, y(X.elev + gs_end * 318) - 4))
    for sct in X.sectors:
        if sct['ceil'] < top and (sct['arr'] or sct['dep']):
            o.append('<line x1="%d" x2="%d" y1="%.1f" y2="%.1f" class="ref"/><text x="%d" y="%.1f" class="tick">%s ceiling %s ft</text>' % (
                L, W - Rm, y(sct['ceil']), y(sct['ceil']), L + 4, y(sct['ceil']) - 4, esc(sct['key']), '{:,}'.format(sct['ceil'])))
    for kd, cs, rwy, typ, pts in segs:
        thr = X.rwys[rwy]
        d = 'M' + ' L'.join('%.1f,%.1f' % (x(nm(q[1], q[2], thr['lat'], thr['lon'])), y(q[3])) for q in pts)
        tip = '%s %s · %s %s · %s–%sZ' % (cs, typ, 'arr' if kd == 'A' else 'dep', rwy, pts[0][0].strftime('%H%M'), pts[-1][0].strftime('%H%M'))
        o.append('<g class="tr %s" data-tip="%s"><path class="hit" d="%s"/><path class="ln %s" d="%s"/></g>' % (
            'ta' if kd == 'A' else 'td', esc(tip), d, 's1' if kd == 'A' else 's2', d))
    main = max({a['rwy'] for a in X.arr} or X.rwys, key=lambda r: sum(1 for a in X.arr if a['rwy'] == r))
    thr = X.rwys[main]
    for i, r in enumerate(prox, 1):
        px, py = x(nm(r['lat'], r['lon'], thr['lat'], thr['lon'])), y(r['alt'])
        o.append('<g data-tip="%s"><circle cx="%.1f" cy="%.1f" r="7" class="px"/><text x="%.1f" y="%.1f" class="pxl">%d</text></g>' % (
            esc('#%d %s / %s · %.1f NM, %d ft' % (i, r['pair'][0], r['pair'][1], r['nm'], r['ft'])), px, py, px + 9, py - 8, i))
    o.append('<line x1="%d" x2="%d" y1="%d" y2="%d" class="axis"/></svg>' % (L, W - Rm, H - B, H - B))
    return '\n'.join(o)

def legend(names):
    return '<div class="legend">' + ''.join('<span><i class="sw s%d"></i>%s</span>' % (k + 1, esc(n)) for k, n in enumerate(names)) + '</div>'

def table(head, rows, cls=''):
    o = ['<table class="%s"><thead><tr>%s</tr></thead><tbody>' % (cls, ''.join('<th>%s</th>' % esc(h) for h in head))]
    for r in rows:
        o.append('<tr>%s</tr>' % ''.join('<td>%s</td>' % c for c in r))
    o.append('</tbody></table>')
    return '\n'.join(o)

def f1(v, d=1): return '—' if v is None else ('%.*f' % (d, v))

def render(X):
    win = X.end - X.start
    rate_a = rate_d = None
    if X.declared:
        a_, _, d_ = X.declared.partition('/'); rate_a = float(a_); rate_d = float(d_ or a_)
    rwys_used = sorted({a['rwy'] for a in X.arr} | {d['rwy'] for d in X.dep})
    per15a = [sum(1 for a in X.arr if b <= a['t'] < b + timedelta(minutes=15)) for b in X.bins]
    per15d = [sum(1 for d in X.dep if b <= d['t'] < b + timedelta(minutes=15)) for b in X.bins]
    hourly = []
    for i in range(len(X.bins)):
        a = sum(per15a[i:i + 4]); d = sum(per15d[i:i + 4])
        if i + 4 <= len(X.bins): hourly.append((a + d, a, d, X.bins[i]))
    busiest = max(hourly) if hourly else None
    own_stats = {p: bin_stats(X, X.own[p]) for p in X.term}
    des_stats = {p: bin_stats(X, X.des[p]) for p in X.term}
    sp_dt = [s['dt'] for s in X.spacing]; sp_nm = [s['nm'] for s in X.spacing if s['nm'] is not None]
    rel_nm = [r['nm'] for r in X.release if r['nm'] is not None]
    prox = sorted(X.prox.values(), key=lambda r: r['t'])
    rname = {'APP': 'terminal', 'DEP': 'departure', 'ARR': 'arrival'}
    term_pos = '; '.join('%s, %s, %s–%s' % (p, rname[X.role[p]], hhmm(max(X.online[p]['first'], X.start)), hhmm(min(X.online[p]['last'], X.end)))
                         for p in X.term if X.online[p]['last'] >= X.start and X.online[p]['first'] <= X.end)
    pos_names = [p for p in X.term]
    tiles = [
        ('Arrivals', len(X.arr), 'crossed the threshold %s–%sZ' % (hhmm(X.start), hhmm(X.end))),
        ('Departures', len(X.dep), 'airborne in window'),
        ('Busiest hour', busiest[0] if busiest else '—', ('%d arr + %d dep from %sZ' % (busiest[1], busiest[2], hhmm(busiest[3]))) if busiest else ''),
        ('Median landing gap', f1(med(sp_dt) / 60 if sp_dt else None) + ' min', 'follower %s NM out at threshold (median)' % f1(med(sp_nm))),
        ('Inside 3 NM, under 800 ft', len(prox), 'airborne pairs above 1000 ft AGL'),
        ('Go-arounds', len(X.goaround), 'detected from track'),
    ]
    o = []
    o.append('<header><h1>%s debrief · %s %s–%sZ</h1><p class="sub">From a EuroScope session log. Runway%s %s. Terminal positions: %s.</p></header>' % (
        X.icao, X.start.strftime('%Y-%m-%d'), hhmm(X.start), hhmm(X.end), 's' if len(rwys_used) > 1 else '', ', '.join(rwys_used), esc(term_pos or 'none matched')))
    o.append('<section class="tiles">' + ''.join('<div class="tile"><div class="k">%s</div><div class="v">%s</div><div class="n">%s</div></div>' % (esc(a), esc(b), esc(c)) for a, b, c in tiles) + '</section>')
    if X.metar:
        o.append('<p class="metar">' + '<br>'.join(esc(m) for m in X.metar) + '</p>')

    # movements
    o.append('<section><h2>Movements per 15 minutes</h2>')
    o.append(legend(['Arrivals', 'Departures']))
    o.append(svg_bars(X, (rate_a / 4) if rate_a else None))
    rows = [[hhmm(b), per15a[i], per15d[i], per15a[i] + per15d[i]] for i, b in enumerate(X.bins)]
    o.append('<details><summary>Table</summary>' + table(['Block (Z)', 'Arr', 'Dep', 'Total'], rows, 'num') + '</details></section>')

    # tracks
    segs = track_segments(X)
    o.append('<section><h2>Tracks inside 45 NM</h2><p class="note">CYHZ arrivals and departures in the window, airborne, sampled every 15 s. Plan view shows the terminal sector boundary and range rings; the profile plots altitude against distance from the runway threshold. Numbered rings are the close pairs listed at the end. Hover a track for its callsign.</p>')
    o.append(legend(['Arrivals', 'Departures']) + '<div class="trkgrid"><figure>' + svg_xy(X, segs, prox) + '<figcaption>Plan view (XY)</figcaption></figure><figure>' + svg_xz(X, segs, prox) + '<figcaption>Profile (XZ)</figcaption></figure></div></section>')

    # loads
    o.append('<section><h2>What each position owned</h2><p class="note">Aircraft tracked by each terminal position while airborne, from the log\'s track starts, handoffs and drops, sampled every 15 s.</p>')
    o.append(legend(pos_names))
    o.append(svg_lines(X, {p: X.own[p] for p in pos_names}, 'Owned aircraft over time'))
    head = ['Block (Z)'] + sum([['%s owned (A/D/O)' % p, 'peak', 'avg'] for p in pos_names], [])
    rows = []
    for i, b in enumerate(X.bins):
        r = [hhmm(b)]
        for p in pos_names:
            s = own_stats[p][i]
            r += ['%d (%d/%d/%d)' % (s['uniq'], s['mix'].count('A'), s['mix'].count('D'), s['mix'].count('O')), s['peak'], f1(s['avg'])]
        rows.append(r)
    o.append(table(head, rows, 'num'))
    # design vs actual
    if len(pos_names) > 1:
        o.append('<h3>The same traffic, split as the sector file designs it</h3><p class="note">Each owned aircraft re-assigned, sample by sample, to the most specific sector containing it (vertical limits and ARRAPT/DEPAPT filters applied), owned by the first online position in that sector\'s OWNER list. Same aircraft, same times; only the split changes.</p>')
        o.append(legend(pos_names))
        o.append(svg_lines(X, {p: X.des[p] for p in pos_names}, 'Owned aircraft, as designed'))
        both = [g for g in X.grid if all(X.online[p]['first'] <= g <= X.online[p]['last'] for p in pos_names)]
        def sm(series):
            n = [len(series.get(g, ())) for g in both] or [0]
            return max(n), sum(n) / len(n)
        imb = lambda S: (100 * sum(1 for g in both if abs(len(S[pos_names[0]].get(g, ())) - len(S[pos_names[1]].get(g, ()))) >= 4) / len(both)) if both else 0
        splits = [('Actual', X.own, 0), ('As designed', X.des, X.handoffs_design)]
        if X.var is not None:
            splits.append(('East arrivals to %s' % X.east_to, X.var, X.handoffs_var))
            o.append('<h3>Variant: %s owns arrivals from the east</h3><p class="note">Arrivals whose first terminal sample lies %g°–%g° true from the airport (%d aircraft: %s) go to %s for their whole time in the terminal, at any altitude, so one controller sequences the straight-in traffic with the downwind traffic; everything else follows the design.</p>' % (
                esc(X.east_to), X.east_brg[0], X.east_brg[1], len(X.east), esc(', '.join(sorted(X.east))), esc(X.east_to)))
            o.append(legend(pos_names))
            o.append(svg_lines(X, {p: X.var[p] for p in pos_names}, 'Owned aircraft, east-arrivals variant'))
        rows = []
        for name, S, ho in splits:
            r = [esc(name)]
            for p in pos_names:
                pk, av = sm(S[p]); r += [pk, f1(av)]
            r += ['%.0f%%' % imb(S), ho]
            rows.append(r)
        o.append(table(['Split (while both open)'] + sum([['%s peak' % p, 'avg'] for p in pos_names], []) + ['Time 4+ apart', 'Inter-position handoffs'], rows, 'num'))
    o.append('</section>')

    # spacing
    o.append('<section><h2>Arrival spacing</h2><p class="note">Gap between successive landings on the same runway, and how far the follower was from the threshold when the leader crossed it (shown only when the follower was established on final: within 1.5 NM of the centreline, heading within 40°).</p>')
    tight = [s for s in X.spacing if s['nm'] is not None and s['nm'] < s['req']]
    o.append('<p>Median gap %s min (%s NM); tightest %s NM. %d of %d under the radar or wake minimum for the pair.</p>' % (
        f1(med(sp_dt) / 60 if sp_dt else None), f1(med(sp_nm)), f1(min(sp_nm) if sp_nm else None), len(tight), len(X.spacing)))
    rows = [[hhmm(s['t']), esc(s['rwy']), '%s (%s)' % (esc(s['lead']), esc(s['lt'])), '%s (%s)' % (esc(s['fol']), esc(s['ft'])),
             '%d:%02d' % divmod(int(s['dt']), 60), ('<b class="flag">%s</b>' if s['nm'] is not None and s['nm'] < s['req'] else '%s') % f1(s['nm']), s['req']] for s in X.spacing]
    if tight:
        o.append(table(['Leader at threshold (Z)', 'Rwy', 'Leader', 'Follower', 'Gap', 'Follower NM', 'Minimum NM'],
                       [r for r, s_ in zip(rows, X.spacing) if s_ in tight], 'num'))
    o.append('<p class="note">Follower distance when the leader crosses the threshold, measured along the centreline; it is close to the tightest point on final. Minimum: 3 NM radar, or the wake minimum where larger (heavy→medium 5, heavy→light 6, heavy→heavy 4, medium→light 4).</p>')
    o.append('<details><summary>All landings</summary>' + table(['Leader at threshold (Z)', 'Rwy', 'Leader', 'Follower', 'Gap', 'Follower NM', 'Minimum NM'], rows, 'num') + '</details></section>')

    # release
    if X.release:
        o.append('<section><h2>Departures released between arrivals</h2><p class="note">At the start of each take-off roll (last stationary sample on the runway), where the next arrival to the same runway was. The IFR rule needs the departure rolling before that arrival is 2 NM out.</p>')
        under = [r for r in X.release if r['nm'] is not None and r['nm'] < 2]
        o.append('<p>Median %s NM; %d of %d take-offs with the next arrival inside 2 NM.</p>' % (f1(med(rel_nm)), len(under), len(rel_nm)))
        rows = [[hhmm(r['t']), esc(r['rwy']), esc(r['cs']), esc(r['next'] or '—'), ('<b class="flag">%s</b>' if r['nm'] is not None and r['nm'] < 2 else '%s') % f1(r['nm']),
                 '—' if r['since'] is None else '%d:%02d' % divmod(int(r['since']), 60)] for r in X.release]
        if under:
            o.append(table(['Roll starts (Z)', 'Rwy', 'Departure', 'Next arrival', 'Its NM out', 'Since last landing'],
                           [[hhmm(r['t']) + ':%02d' % r['t'].second, esc(r['rwy']), esc(r['cs']), esc(r['next']), '<b class="flag">%s</b>' % f1(r['nm']),
                             '—' if r['since'] is None else '%d:%02d' % divmod(int(r['since']), 60)] for r in under], 'num'))
        o.append('<details><summary>All take-offs</summary>' + table(['Roll starts (Z)', 'Rwy', 'Departure', 'Next arrival', 'Its NM out', 'Since last landing'], rows, 'num') + '</details>')
        ax = [d['axot'] for d in X.dep if d['axot'] is not None]
        o.append('<p class="note">Taxi-out (first movement to airborne): median %s min, longest %s min.</p></section>' % (f1(med(ax)), f1(max(ax) if ax else None)))

    # terminal
    o.append('<section><h2>From 40 NM to touchdown</h2>')
    o.append('<p>Median %s min and %s NM flown from the 40 NM ring (median %s NM more than direct). Orbits or holds detected: %d. Go-arounds: %d.</p>' % (
        f1(med([t['mins'] for t in X.term40])), f1(med([t['flown'] for t in X.term40])), f1(med([t['extra'] for t in X.term40])), len(X.holds), len(X.goaround)))
    rows = [[esc(t['cs']), f1(t['mins']), f1(t['flown']), f1(t['extra']), t['gs40']] for t in sorted(X.term40, key=lambda t: -t['extra'])]
    o.append('<details><summary>Per arrival</summary>' + table(['Arrival', 'Min from 40 NM', 'NM flown', 'Extra NM', 'GS at 40 NM'], rows, 'num') + '</details>')
    if X.holds:
        o.append(table(['Orbit/hold', 'Start (Z)', 'Alt', 'NM out', 'Min'], [[esc(h['cs']), hhmm(h['t']), h['alt'], f1(h['d']), f1(h['mins'])] for h in X.holds], 'num'))
    if X.goaround:
        o.append(table(['Go-around', 'Time (Z)', 'Lowest AGL'], [[esc(g['cs']), hhmm(g['t']), g['low']] for g in X.goaround], 'num'))
    o.append('</section>')

    # proximity
    o.append('<section><h2>Airborne pairs inside 3 NM and under 800 ft</h2><p class="note">Sampled every 5 s; both more than 1000 ft above the field and within 45 NM; closest point shown. Under 800 ft allows for the 200 ft Mode C tolerance on a 1000 ft assignment, so these are pairs that were neither 3 NM nor 1000 ft apart. Owners are who had each aircraft at that moment; a pair split across two positions needed coordination.</p>')
    if prox:
        kinds = {'AA': 'arr/arr', 'AD': 'arr/dep', 'DD': 'dep/dep'}
        rows = [[str(i), hhmm(r['t']) + ':%02d' % r['t'].second, '%s / %s' % (esc(r['pair'][0]), esc(r['pair'][1])), kinds.get(r['kinds'], 'other'),
                 '<b class="flag">%s</b>' % f1(r['nm']), r['ft'], r['alt'], '%s / %s' % (esc(r['owners'][0] or '—'), esc(r['owners'][1] or '—'))] for i, r in enumerate(prox, 1)]
        o.append(table(['#', 'Closest (Z)', 'Pair', 'Type', 'NM', 'ft apart', 'Alt', 'Owners'], rows, 'num'))
    else:
        o.append('<p>None.</p>')
    o.append('</section>')
    o.append('<footer><p>Limits: positions are what this controller\'s client received (5 s, within range); altitudes are pilot-client true altitudes; speeds are ground speeds; instructions are not in the log, so these figures describe what was flown, not who decided it. Internal use: names pilots\' callsigns.</p></footer>')
    return PAGE.replace('{{TITLE}}', '%s debrief %s' % (X.icao, X.start.strftime('%Y-%m-%d %H%MZ'))).replace('{{BODY}}', '\n'.join(o))

PAGE = '''<!DOCTYPE html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>{{TITLE}}</title><style>
.viz-root{color-scheme:light;--surface-1:#fff;--page:#f9f9f9;--text-primary:#191919;--text-secondary:#666;--grid:#e7e7e7;--axis:#c2c2c2;--series-1:#257de0;--series-2:#f47230;--series-3:#00b894;--critical:#dc3c3d;--ring:rgba(11,11,11,.10)}
@media (prefers-color-scheme:dark){:root:where(:not([data-theme="light"])) .viz-root{color-scheme:dark;--surface-1:#191919;--page:#0b0b0b;--text-primary:#efefef;--text-secondary:#9c9c9c;--grid:#303030;--axis:#474747;--series-1:#338ced;--series-2:#e76624;--series-3:#00a888;--critical:#dc3c3d;--ring:rgba(255,255,255,.10)}}
:root[data-theme="dark"] .viz-root{color-scheme:dark;--surface-1:#191919;--page:#0b0b0b;--text-primary:#efefef;--text-secondary:#9c9c9c;--grid:#303030;--axis:#474747;--series-1:#338ced;--series-2:#e76624;--series-3:#00a888;--critical:#dc3c3d;--ring:rgba(255,255,255,.10)}
*{box-sizing:border-box}body{margin:0}
.viz-root{background:var(--page);color:var(--text-primary);font:14px/1.45 system-ui,-apple-system,"Segoe UI",sans-serif;min-height:100vh;padding:24px}
.viz-root>*{max-width:980px;margin-left:auto;margin-right:auto}
h1{font-size:22px;margin:0 0 4px}h2{font-size:17px;margin:0 0 8px}h3{font-size:15px;margin:20px 0 6px}
.sub,.note,footer{color:var(--text-secondary)}.note{font-size:13px;margin:0 0 10px}
section{background:var(--surface-1);border:1px solid var(--ring);border-radius:10px;padding:16px 18px;margin-top:16px}
.tiles{display:grid;grid-template-columns:repeat(auto-fit,minmax(140px,1fr));gap:12px;background:none;border:0;padding:0}
.tile{background:var(--surface-1);border:1px solid var(--ring);border-radius:10px;padding:12px 14px}
.tile .k{color:var(--text-secondary);font-size:12px}.tile .v{font-size:26px;font-weight:600;margin:2px 0}.tile .n{color:var(--text-secondary);font-size:12px}
.metar{font:12px ui-monospace,Consolas,monospace;color:var(--text-secondary);margin:12px auto 0}
.chart{width:100%;height:auto;display:block}.grid{stroke:var(--grid);stroke-width:1}.axis{stroke:var(--axis);stroke-width:1}
.ref{stroke:var(--text-secondary);stroke-dasharray:4 4;stroke-width:1}
.tick,.dl{fill:var(--text-secondary);font-size:11px;font-variant-numeric:tabular-nums}.dl{fill:var(--text-primary)}
.bar{stroke:var(--surface-1);stroke-width:2;paint-order:stroke}.s1{fill:var(--series-1)}.s2{fill:var(--series-2)}.s3{fill:var(--series-3)}
.ln{fill:none;stroke-width:2;stroke-linejoin:round}.ln.s1{stroke:var(--series-1)}.ln.s2{stroke:var(--series-2)}.ln.s3{stroke:var(--series-3)}
.xh{stroke:var(--text-secondary);stroke-width:1}
.trkgrid{display:grid;grid-template-columns:minmax(0,5fr) minmax(0,6fr);gap:16px;align-items:start}
@media(max-width:820px){.trkgrid{grid-template-columns:minmax(0,1fr)}}
figure{margin:0}figcaption{color:var(--text-secondary);font-size:12px;text-align:center;margin-top:4px}
.ring{fill:none;stroke:var(--grid);stroke-width:1}.sector{fill:none;stroke:var(--axis);stroke-width:1.2;stroke-dasharray:5 3}
.rwy{stroke:var(--text-primary);stroke-width:3;stroke-linecap:round}
.trk .ln{stroke-width:1.5;opacity:.6}.trk .hit{fill:none;stroke:transparent;stroke-width:9;pointer-events:stroke}
.trk.dim .tr .ln{opacity:.12}.trk.dim .tr.hot .ln{opacity:1;stroke-width:2.5}
.px{fill:none;stroke:var(--critical);stroke-width:2}.pxl{fill:var(--critical);font-size:11px;font-weight:600}
.legend{display:flex;gap:16px;font-size:12px;color:var(--text-secondary);margin:0 0 6px}.legend i{display:inline-block;width:10px;height:10px;border-radius:2px;margin-right:6px;vertical-align:-1px}
.sw.s1{background:var(--series-1)}.sw.s2{background:var(--series-2)}.sw.s3{background:var(--series-3)}
table{border-collapse:collapse;width:100%;font-size:13px;margin:8px 0}th,td{padding:5px 8px;border-bottom:1px solid var(--grid);text-align:left}
th{color:var(--text-secondary);font-weight:500}table.num td{font-variant-numeric:tabular-nums}
.flag{color:var(--critical)}.flag::before{content:"▲ ";font-size:10px}
details summary{cursor:pointer;color:var(--text-secondary);font-size:13px;margin-top:6px}
footer{font-size:12px;margin-top:16px}
#tip{position:fixed;pointer-events:none;background:var(--surface-1);color:var(--text-primary);border:1px solid var(--ring);border-radius:6px;padding:6px 8px;font-size:12px;box-shadow:0 2px 8px rgba(0,0,0,.15);display:none;z-index:9}
</style></head><body><div class="viz-root">{{BODY}}<div id="tip"></div></div>
<script>
(function(){
  var tip=document.getElementById('tip');
  function show(e,nodes){tip.textContent='';nodes.forEach(function(n){tip.appendChild(n)});tip.style.display='block';
    var x=Math.min(e.clientX+12,window.innerWidth-tip.offsetWidth-8);tip.style.left=x+'px';tip.style.top=(e.clientY+12)+'px';}
  function hide(){tip.style.display='none'}
  document.querySelectorAll('svg.trk [data-tip]').forEach(function(g){
    var svg=g.closest('svg');
    g.addEventListener('pointermove',function(e){var d=document.createElement('div');d.textContent=g.getAttribute('data-tip');show(e,[d]);
      if(g.classList.contains('tr')){svg.classList.add('dim');g.classList.add('hot');}});
    g.addEventListener('pointerleave',function(){hide();svg.classList.remove('dim');g.classList.remove('hot');});});
  document.querySelectorAll('.bar').forEach(function(b){
    b.addEventListener('pointermove',function(e){var d=document.createElement('div');d.textContent=b.getAttribute('data-tip');show(e,[d])});
    b.addEventListener('pointerleave',hide);});
  document.querySelectorAll('svg.lines').forEach(function(s){
    var grid=JSON.parse(s.getAttribute('data-grid')),ser=JSON.parse(s.getAttribute('data-series')),names=Object.keys(ser);
    var xh=s.querySelector('.xh'),vb=s.viewBox.baseVal,L=34,R=vb.width-96;
    s.addEventListener('pointermove',function(e){
      var r=s.getBoundingClientRect(),px=(e.clientX-r.left)*vb.width/r.width;
      var i=Math.round((px-L)/(R-L)*(grid.length-1));if(i<0||i>=grid.length){hide();xh.style.display='none';return}
      var x=L+(R-L)*i/(grid.length-1);xh.setAttribute('x1',x);xh.setAttribute('x2',x);xh.style.display='';
      var h=document.createElement('div');h.textContent=grid[i]+'Z';h.style.color='var(--text-secondary)';var out=[h];
      names.forEach(function(n){var d=document.createElement('div');var b=document.createElement('b');b.textContent=ser[n][i];d.appendChild(b);d.appendChild(document.createTextNode(' '+n));out.push(d)});
      show(e,out);});
    s.addEventListener('pointerleave',function(){hide();xh.style.display='none'});});
})();
</script></body></html>'''


def main():
    ap = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    ap.add_argument('--log', required=True); ap.add_argument('--airport', required=True)
    ap.add_argument('--start', required=True); ap.add_argument('--end', required=True)
    ap.add_argument('--sct', required=True); ap.add_argument('--ese', required=True)
    ap.add_argument('--sectors', default='', help='ESE sector names to model, comma-separated (e.g. CYHZ_APP,CYHZ_FI_APP)')
    ap.add_argument('--elev', type=int, default=None, help='field elevation, ft (default: from stationary aircraft in the log)')
    ap.add_argument('--positions', help='extra controller callsigns to analyse, comma-separated (default: the airport\'s _APP, _DEP, _ARR)')
    ap.add_argument('--declared', help='declared AAR/ADR, e.g. 22/22')
    ap.add_argument('--metar', action='append')
    ap.add_argument('--east-to', help='variant split: log callsign that owns arrivals entering from --east-brg, at all altitudes')
    ap.add_argument('--east-brg', default='0-180', help='bearing sector from the airport, degrees true, e.g. 0-180')
    ap.add_argument('--json', help='also write the measurements as JSON')
    ap.add_argument('--out', required=True)
    a = ap.parse_args()
    X = build(a)
    open(a.out, 'w', encoding='utf-8').write(render(X))
    if a.json:
        dump = dict(arrivals=X.arr, departures=X.dep, spacing=X.spacing, release=X.release, term40=X.term40,
                    holds=X.holds, goarounds=X.goaround, proximity=list(X.prox.values()))
        json.dump(dump, open(a.json, 'w'), default=str, indent=1)
    print('arr %d dep %d spacing %d prox %d holds %d GA %d -> %s' % (
        len(X.arr), len(X.dep), len(X.spacing), len(X.prox), len(X.holds), len(X.goaround), a.out))

if __name__ == '__main__':
    main()
