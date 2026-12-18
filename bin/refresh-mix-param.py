#!/usr/bin/env python3
"""
Refresh the fleet-mix parameter (_mix) in data/runway-configs.json from history.

    python3 bin/refresh-mix-param.py CYYZ CYVR CYHZ        # last 30 days
    python3 bin/refresh-mix-param.py --days 60 CYYZ

The mix is a per-airport parameter: capacity is not modulated with next hour's
demand. Refresh it deliberately (e.g. once a season) and commit the result;
the server's copy of runway-configs.json must only change through git, or the
deploy stops on a dirty tree. Reads /api/v1/aar/calculate?source=hist.
"""
import argparse, json, os, sys, urllib.request
from datetime import datetime, UTC

ap = argparse.ArgumentParser()
ap.add_argument('airports', nargs='+')
ap.add_argument('--days', type=int, default=30)
ap.add_argument('--base', default='https://atfm.momentaryshutter.com')
ap.add_argument('--min', type=int, default=50, help='flights needed to set a parameter (default 50)')
a = ap.parse_args()
path = os.path.join(os.path.dirname(__file__), '..', 'data', 'runway-configs.json')
cfg = json.load(open(path, encoding='utf-8'))
for icao in (x.upper() for x in a.airports):
    if icao not in cfg:
        print(f"{icao}: not in runway-configs.json"); continue
    url = f"{a.base}/api/v1/aar/calculate?airport={icao}&source=hist&days={a.days}"
    req = urllib.request.Request(url, headers={'User-Agent': 'atfm-tools refresh-mix-param'})
    c = json.load(urllib.request.urlopen(req, timeout=30))
    n_arr, n_dep = c.get('mix_n') or 0, (c.get('dep_mix') or {}).get('n') or 0
    if n_arr < a.min:
        print(f"{icao}: only {n_arr} arrivals in {a.days} d - parameter not set"); continue
    r = lambda b: {k: round(v, 3) for k, v in sorted(b.items(), key=lambda kv: -kv[1]) if v >= 0.005}
    cfg[icao]['_mix'] = {
        'arr': r(c['arr_mix']['buckets']), 'dep': r(c['dep_mix']['buckets']) if n_dep >= a.min else r(c['arr_mix']['buckets']),
        'n_arr': n_arr, 'n_dep': n_dep,
        '_from': f"atfm-tools history, {a.days} d to {datetime.now(UTC):%Y-%m-%d}; key = wake|approach category",
    }
    w = c['arr_mix']['wake_pct']
    print(f"{icao}: arr n={n_arr} L {w['L']} M {w['M']} H {w['H']} J {w['J']} MI {c['arr_mix']['mix_index']}  dep n={n_dep}")
open(path, 'w', encoding='utf-8').write(json.dumps(cfg, indent=2, ensure_ascii=False) + "\n")
