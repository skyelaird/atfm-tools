# 2026-12-13 — NAV CANADA NOTAMs → TopSky / vATIS (v0.7.93–0.7.99)

- **TopSky cannot get times from CFPS NOTAMs.** Pointed straight at CFPS, TopSky matches the
  area name in E) but writes no schedule (`notamLogD.txt` empty after "Area CYD744"): CFPS wraps
  each NOTAM in JSON-in-JSON, so TopSky receives literal `\n`. Fixed by publishing an AUP file
  (`/topsky/aup.txt`, we parse B/C/D) — verified live: CYD703/739/740/743/744 14 Dec 1400–2100.
- **Negative result: TopSky's NOTAM source cannot point at this server.** Both the `<NOTAM>`
  wrapper (`/topsky/notam/`) and a CFPS-shaped wrapper (`/topsky/notamj/`) left the NOTAM window
  "stuck loading" and blocked the AUP fetch (amber) until reverted to CFPS. curl from the same PC
  gets the files in ~0.15 s. Suspect Cloudflare connection handling vs TopSky's NOTAM downloader;
  untested fix is a DNS-only (grey-cloud) subdomain. The two feeds are still published, unused.
- **vATIS has no URL source for free text.** The external generator (and EuroScope's ATIS URL)
  replace the whole ATIS and lose presets/conditions, so RSC stays a manual paste via `rsc.html`.
  vATIS free text truncates at a colon or double space, hence the output cleaning.
