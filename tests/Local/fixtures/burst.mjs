// Starts runs at once over the WebSocket of the hosted entry, in waves, and
// counts the starts and the refusals. Used by tests/Local/DailyCapTest.php.
// Each run is `return 1;`; the client does no retry.
//
//   node burst.mjs URL TOKEN VERSION WAVES SIZE GAP_MS

const [url, token, version, waves, size, gap] = process.argv.slice(2);
const wsUrl = url.replace(/^http/, "ws") + "/ws";
const counts = { started: 0, refused: 0, other: 0 };

function one() {
  return new Promise((resolve) => {
    const ws = new WebSocket(wsUrl, { headers: { authorization: `Bearer ${token}` } });
    ws.onopen = () =>
      ws.send(JSON.stringify({
        type: "run",
        version,
        runId: crypto.randomUUID().replace(/-/g, ""),
        source: "return 1;",
        tools: [],
        limits: { timeoutMs: 5000, maxToolCalls: 10, maxOutputBytes: 100000, maxMemoryBytes: 67108864 },
        inputs: { nowMs: Date.now(), seed: 1 },
        keep: false,
      }));
    ws.onmessage = (event) => {
      const message = JSON.parse(event.data);
      if (message.type === "started") counts.started++;
      else if (message.type === "fault") message.reason === "capacity" ? counts.refused++ : counts.other++;
    };
    ws.onerror = () => {};
    ws.onclose = () => resolve();
  });
}

const all = [];
for (let w = 0; w < Number(waves); w++) {
  for (let i = 0; i < Number(size); i++) all.push(one());
  if (w + 1 < Number(waves)) await new Promise((resolve) => setTimeout(resolve, Number(gap)));
}
await Promise.all(all);
process.stdout.write(JSON.stringify(counts) + "\n");
