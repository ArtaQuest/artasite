// Replays an op script through the TypeScript meter and prints the readings as JSON (used by compare_ts_py.py).
// usage: node run_script.ts <script.json> <out.json>
import { readFileSync, writeFileSync } from "node:fs";
import { LivePaceMeter } from "./artacast-pace-meter.ts";

type Op = ["push", number] | ["phrase", number, number, number] | ["interim", number, number, number];
type Script = { name: string; delay: number; seconds: number; pre: Op[]; per_second: Record<string, Op[]> };

const script: Script = JSON.parse(readFileSync(process.argv[2], "utf8"));
const m = new LivePaceMeter({ displayDelayS: script.delay });
const apply = (op: Op) => {
  if (op[0] === "push") m.push(op[1]);
  else if (op[0] === "phrase") m.pushPhrase(op[1], op[2], op[3]);
  else m.setInterim(op[1], op[2], op[3]);
};
for (const op of script.pre) apply(op);
const out: (number | null)[][] = [];
for (let now = 1; now <= script.seconds; now += 1) {
  for (const op of script.per_second[String(now)] ?? []) apply(op);
  const r = m.tick(now);
  out.push([r.at, r.speedWpm, r.accelWpmPerS, r.feltSpeedWpm, r.feltAccelWpmPerS]);
}
writeFileSync(process.argv[3], JSON.stringify(out));
