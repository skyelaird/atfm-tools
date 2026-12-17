#!/usr/bin/env python3
"""Arrival runway occupancy (threshold -> clear) from runway/taxiway geometry.

Reads a Little Navmap scenery database (e.g. little_navmap_msfs24.sqlite),
finds every taxiway leaving each runway (distance from the landing threshold,
exit angle), and estimates a medium jet's ROT to the first exit it can make.

  python3 rot-geometry.py <little_navmap.sqlite> CYHZ CYYT ...

Model (2026-12-17): touchdown 400 m past the threshold at 132 kt GS (140 kt
over the threshold); decelerate to the exit speed - 40 kt for exits <=45 deg,
25 kt for <=70 deg, 15 kt otherwise - at up to 1.5 m/s2 ("normal") or 2.2 m/s2
("firm"); never below 1.0 m/s2, rolling at 30 kt if the exit is far; 10 s from
the exit to clear of the runway. Exit angle is taken from the first taxi
segment, so it is approximate. See docs/sessions/2026-12-17_rot-geometry.md.
"""
import sqlite3, math, sys

R = 6371000.0
KT = 0.514444
VTD, VAPP, TD, VROLL, CLEAR = 132 * KT, 140 * KT, 400.0, 30 * KT, 10.0


def enu(lat0, lon0, lat, lon):
    return (math.radians(lon - lon0) * R * math.cos(math.radians(lat0)), math.radians(lat - lat0) * R)


def exits(c, icao):
    row = c.execute("select airport_id from airport where ident=?", (icao,)).fetchone()
    if not row:
        return None
    aid = row[0]
    rws = c.execute("select primary_end_id,secondary_end_id,width,primary_lonx,primary_laty,"
                    "secondary_lonx,secondary_laty from runway where airport_id=?", (aid,)).fetchall()
    paths = c.execute("select type,name,start_lonx,start_laty,end_lonx,end_laty from taxi_path "
                      "where airport_id=?", (aid,)).fetchall()
    out = {}
    for pe, se, width, plon, plat, slon, slat in rws:
        for eid, lon0, lat0, lon1, lat1 in ((pe, plon, plat, slon, slat), (se, slon, slat, plon, plat)):
            name, off = c.execute("select name,offset_threshold from runway_end where runway_end_id=?", (eid,)).fetchone()
            ex, ey = enu(lat0, lon0, lat1, lon1)
            L = math.hypot(ex, ey); ux, uy = ex / L, ey / L
            thr = off * 0.3048
            half = max(15, width * 0.3048 / 2)
            found = []
            for t, n, ax, ay, bx, by in paths:
                if t in ('R', 'V', 'N'):
                    continue
                p = enu(lat0, lon0, ay, ax); q = enu(lat0, lon0, by, bx)
                at1, xt1 = p[0] * ux + p[1] * uy, -p[0] * uy + p[1] * ux
                at2, xt2 = q[0] * ux + q[1] * uy, -q[0] * uy + q[1] * ux
                in1, in2 = abs(xt1) <= half, abs(xt2) <= half
                cross = (xt1 > 0) != (xt2 > 0)
                if not (in1 or in2 or cross) or (in1 and in2):
                    continue
                at = at1 + xt1 / (xt1 - xt2) * (at2 - at1) if cross and xt1 != xt2 else (at1 if in1 else at2)
                if not (-50 < at < L + 50):
                    continue
                for ox, oy, oxt in ((p[0], p[1], xt1), (q[0], q[1], xt2)):
                    if abs(oxt) <= half:
                        continue
                    dx, dy = ox - ux * at, oy - uy * at
                    dl = math.hypot(dx, dy)
                    if dl < 5:
                        continue
                    ang = math.degrees(math.acos(max(-1, min(1, (dx * ux + dy * uy) / dl))))
                    found.append((round(at - thr), round(ang), (n or '').strip() or '?'))
            found.sort(); merged = []
            for f in found:
                if merged and abs(f[0] - merged[-1][0]) < 40 and f[2] == merged[-1][2]:
                    continue
                merged.append(f)
            out[name.strip()] = {'lda_m': round(L - thr), 'exits': merged}
    return out


def rot_for(dist, ang, amax, amin=1.0):
    vex = (40 if ang <= 45 else 25 if ang <= 70 else 15) * KT
    room = dist - TD
    if room <= 0:
        return None
    need = (VTD ** 2 - vex ** 2) / (2 * room)
    if need > amax:
        return None
    a = max(need, amin)
    vr = max(vex, VROLL) if a == amin else vex
    t_dec, d_dec = (VTD - vr) / a, (VTD ** 2 - vr ** 2) / (2 * a)
    return TD / VAPP + t_dec + max(0, room - d_dec) / vr + ((vr - vex) / 2.0 if vr > vex else 0) + CLEAR


def best(exs, amax):
    for dist, ang, name in sorted(exs):
        if ang <= 100:
            t = rot_for(dist, ang, amax)
            if t:
                return round(t), name, dist, ang
    return None


if __name__ == '__main__':
    db = sqlite3.connect('file:' + sys.argv[1] + '?mode=ro&immutable=1', uri=True)
    c = db.cursor()
    for apt in sys.argv[2:]:
        rws = exits(c, apt)
        if not rws:
            print(apt, 'not in database'); continue
        for rw, v in sorted(rws.items()):
            if v['lda_m'] < 1300:
                continue
            fmt = lambda r: f"{r[0]:3}s via {r[1]} @{round(r[2] * 3.281):5}ft {r[3]:3}deg" if r else "  none"
            print(f"{apt} {rw:4} LDA {round(v['lda_m'] * 3.281):5}ft | normal {fmt(best(v['exits'], 1.5))} | firm {fmt(best(v['exits'], 2.2))}")
