// Generates live-parity scenarios: raw client payloads (page pushes and station journals),
// with millisecond times, for ScreensPizza's LiveParityTest and the dashboard's mirror.test.ts.
// Usage: node tests/fixtures/live-parity-gen.mjs tests/fixtures/live-parity.json
// then PARITY_WRITE=1 vendor/bin/phpunit --filter LiveParityTest adds the server's numbers.
import { writeFileSync } from "node:fs";

const T0 = Date.parse("2026-12-10T13:00:00.000Z"); // 08:00 New York
const NOW = T0 + 3 * 3600_000;
const ROOMS = ["make-line-1001", "boh-1001"];
const B32 = "0123456789ABCDEFGHJKMNPQRSTVWXYZ";

function rng(seed) {
  let s = seed >>> 0;
  return () => ((s = (Math.imul(s ^ (s >>> 15), 0x2c1b3c6d) + 0x9e3779b9) >>> 0) / 2 ** 32);
}

function makeUlid(r, at) {
  let head = "";
  for (let i = 9; i >= 0; i--) head += B32[Math.floor(at / 32 ** i) % 32];
  let tail = "";
  for (let i = 0; i < 16; i++) tail += B32[Math.floor(r() * 32)];
  return head + tail;
}

const iso = (ms) => new Date(ms).toISOString();

/** Splits [a, b) into consecutive pieces with random states. */
function pieces(r, a, b, states, minS, maxS) {
  const out = [];
  let t = a;
  while (t < b) {
    const len = (minS + r() * (maxS - minS)) * 1000;
    const end = Math.min(b, t + Math.round(len));
    out.push([t, end, states[Math.floor(r() * states.length)]]);
    t = end;
  }
  return out;
}

function scenario(seed, { stationSkewMs = [0, 0], pageSkewMs = 0, hear = [true, true], speak = true } = {}) {
  const r = rng(seed);
  const ms = () => Math.floor(r() * 1000);
  const id = (at) => makeUlid(r, at);
  const page = [];
  const stations = [[], []];
  const add = (list, row) => list.push(row);
  // Sessions on each tile: 2-3 stretches between 0 and 170 min.
  ROOMS.forEach((room, k) => {
    const cuts = [0, 40 + r() * 20, 65 + r() * 10, 115 + r() * 15, 125 + r() * 10, 165 + r() * 5].map((m) => T0 + Math.round(m * 60_000) + ms());
    for (let i = 0; i + 1 < cuts.length; i += 2) {
      const [a, b] = [cuts[i] + k * 1500, cuts[i + 1]];
      add(page, { id: id(a), room, kind: "session", state: null, surface: k === 1 && i === 2 ? "pip" : "page", started_at: iso(a), ended_at: iso(b), talking_seconds: 0, end_reason: null });
      pieces(r, a, b, ["visible", "visible", "visible", "no_face", "covered", "unverified"], 5, 240).forEach(([x, y, state]) =>
        add(page, { id: id(x), room, kind: "camera", state, surface: "page", started_at: iso(x), ended_at: iso(y), talking_seconds: 0, end_reason: null }),
      );
      pieces(r, a, b, ["open", "open", "open", "dead"], 20, 400).forEach(([x, y, state]) => {
        const talk = state === "open" ? Math.round(((y - x) / 1000) * r() * 0.4) : 0;
        add(page, { id: id(x), room, kind: "mic", state, surface: "page", started_at: iso(x), ended_at: iso(y), talking_seconds: talk, end_reason: null });
      });
      // The manager's own speaking (strict talking rule): bursts of 0.5-8 s while connected.
      if (speak) {
        for (let t = a + 2000 + ms(); t < b; ) {
          const len = Math.round((0.5 + r() * 7.5) * 1000);
          if (t + len < b) add(page, { id: id(t), room, kind: "speak", state: null, surface: "page", started_at: iso(t), ended_at: iso(t + len), talking_seconds: 0, end_reason: null });
          t += len + Math.round((2 + r() * 40) * 1000) + ms();
        }
      }
      // A still face (a photo) now and then.
      if (i === 2) {
        const sa = a + 600_000 + ms();
        add(page, { id: id(sa), room, kind: "liveness", state: "static", surface: "page", started_at: iso(sa), ended_at: iso(sa + 240_000 + ms()), talking_seconds: 0, end_reason: null });
      }
      // The station's side of the same connection, on the station's clock.
      const sk = stationSkewMs[k];
      const [ma, mb] = [a + 1300 + ms(), b - 700 - ms()];
      const st = stations[k];
      st.push({ id: id(ma), kind: "manager", state: "42", started_at: iso(ma + sk), ended_at: iso(mb + sk) });
      let t = ma;
      while (t < mb) {
        t += Math.round((1 + r() * 30) * 1000) + ms();
        const len = Math.round((0.2 + r() * 6) * 1000);
        if (t + len < mb) st.push({ id: id(t), kind: "talk", state: "42", started_at: iso(t + sk), ended_at: iso(t + len + sk) });
        t += len;
      }
      pieces(r, ma, mb, ["v", "v", "v", "gap"], 3, 200)
        .filter(([, , s]) => s === "v")
        .forEach(([x, y]) => st.push({ id: id(x), kind: "video", state: "42", started_at: iso(x + sk), ended_at: iso(y + sk) }));
      // The manager's audio arriving (st_hear), with gaps, on a station that sends it.
      if (hear[k]) {
        pieces(r, ma, mb, ["h", "h", "h", "h", "gap"], 5, 300)
          .filter(([, , s]) => s === "h")
          .forEach(([x, y]) => st.push({ id: id(x), kind: "hear", state: "42", started_at: iso(x + sk), ended_at: iso(y + sk) }));
      }
    }
    // Station-wide states over the whole time, on the station's clock.
    const sk = stationSkewMs[k];
    const st = stations[k];
    const [wa, wb] = [T0 - 600_000, T0 + 172 * 60_000];
    const kinds = { display: ["shown", "shown", "shown", "hidden"], audio: ["heard", "heard", "heard", "silent"], camera: ["ok", "ok", "covered", "off"], mic: ["dead", "off", "missing"] };
    Object.entries(kinds).forEach(([kind, states]) =>
      pieces(r, wa, wb, states, 10, kind === "mic" ? 1500 : 600)
        .filter(([, , s], i) => kind !== "mic" || i % 2 === 1)
        .forEach(([x, y, state]) => st.push({ id: id(x), kind, state, started_at: iso(x + sk), ended_at: iso(y + sk) })),
    );
    st.push({ id: id(wa), kind: "online", state: null, started_at: iso(wa + sk), ended_at: iso(wb + sk) });
    // Another manager at the station earlier: their rows are not this person's.
    const oa = T0 - 3600_000 + ms();
    st.push({ id: id(oa), kind: "manager", state: "43", started_at: iso(oa + sk), ended_at: iso(oa + 1200_000 + sk) });
    st.push({ id: id(oa + 5000), kind: "talk", state: "43", started_at: iso(oa + 5000 + sk), ended_at: iso(oa + 9000 + sk) });
  });
  // The main tile: switches between the two tiles.
  pieces(r, T0 + 2000, T0 + 168 * 60_000, [0, 1], 60, 900).forEach(([x, y, k]) =>
    page.push({ id: id(x), room: ROOMS[k], kind: "main", state: null, surface: "page", started_at: iso(x), ended_at: iso(y), talking_seconds: 0, end_reason: null }),
  );
  // Talk to All, now and then.
  const ta = T0 + 30 * 60_000 + ms();
  page.push({ id: id(ta), room: null, kind: "talk_all", state: null, surface: "page", started_at: iso(ta), ended_at: iso(ta + 47_321), talking_seconds: 0, end_reason: null });
  // The page's clock.
  page.forEach((row) => {
    row.started_at = iso(Date.parse(row.started_at) + pageSkewMs);
    row.ended_at = iso(Date.parse(row.ended_at) + pageSkewMs);
  });
  // The stations' first push, at the cut: their whole journal then, open segments ending at the
  // cut (same ids, extended by the later push); the later push has what had not ended by then.
  const cut = T0 + 80 * 60_000;
  const split = (list, k) => {
    const c = cut + stationSkewMs[k];
    return [
      list.filter((row) => Date.parse(row.started_at) < c).map((row) => (Date.parse(row.ended_at) > c ? { ...row, ended_at: iso(c) } : row)),
      list.filter((row) => Date.parse(row.ended_at) > c),
    ];
  };
  return {
    seed,
    now: iso(NOW),
    page_sent_at: iso(NOW + pageSkewMs),
    page: page.sort((x, y) => Date.parse(x.started_at) - Date.parse(y.started_at)),
    stations: ROOMS.map((room, k) => {
      const [first, rest] = split(stations[k], k);
      return { room, first_sent_at: iso(cut + stationSkewMs[k]), sent_at: iso(NOW + stationSkewMs[k]), first, rest };
    }),
    untils: [30, 77.5, 80, 131.25, 175].map((m) => iso(T0 + Math.round(m * 60_000))),
  };
}

const out = [
  scenario(1),
  scenario(3, { stationSkewMs: [0, 90_000] }),
  scenario(4, { pageSkewMs: 75_000 }),
  scenario(5, { stationSkewMs: [-30_000, 0], pageSkewMs: -20_000, hear: [true, false] }),
  scenario(7, { speak: false }),
];
writeFileSync(process.argv[2], JSON.stringify(out));
console.log(out.map((s) => `${s.seed}: page ${s.page.length}, stations ${s.stations.map((x) => x.first.length + x.rest.length).join("+")}`).join("\n"));
