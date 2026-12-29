// Minimal Chrome DevTools Protocol evaluator used by tests/browser-smoke.sh.
// Usage: bun tests/cdp-eval.mjs <ws-url> <js-expression>
const [wsUrl, expression] = process.argv.slice(2);
if (!wsUrl || !expression) {
  console.error('usage: cdp-eval.mjs <ws-url> <js-expression>');
  process.exit(2);
}

const socket = new WebSocket(wsUrl);
await new Promise((resolve, reject) => {
  socket.addEventListener('open', resolve, { once: true });
  socket.addEventListener('error', reject, { once: true });
});

const result = await new Promise((resolve) => {
  const onMessage = async (event) => {
    const data = typeof event.data === 'string' ? event.data : await event.data.text();
    const msg = JSON.parse(data);
    if (msg.id !== 1) return;
    socket.removeEventListener('message', onMessage);
    resolve(msg.result);
  };
  socket.addEventListener('message', onMessage);
  socket.send(JSON.stringify({
    id: 1,
    method: 'Runtime.evaluate',
    params: { expression, returnByValue: true, awaitPromise: true },
  }));
});

if (result.exceptionDetails) {
  console.error(result.exceptionDetails.exception?.description || result.exceptionDetails.text);
  process.exit(1);
}
console.log(JSON.stringify(result.result.value));
socket.close();
