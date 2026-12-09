const recipientMatches = (message, recipient) => message.To?.some((address) => address.Address?.toLowerCase() === recipient);

async function search(mailpit, recipient, signal) {
  const url = new URL('/api/v1/search', mailpit);
  url.searchParams.set('query', `to:${recipient}`);
  const response = await fetch(url, { redirect: 'error', signal });
  if (!response.ok) throw new Error(`Mailpit search failed: HTTP ${response.status}`);
  return { messages: (await response.json()).messages ?? [], date: response.headers.get('date') };
}

export async function beforeMailAction(mailpit, email) {
  const recipient = email.toLowerCase();
  const { messages, date } = await search(mailpit, recipient, AbortSignal.timeout(5000));
  const after = Date.parse(date);
  if (!Number.isFinite(after)) throw new Error('Mailpit did not report its clock for the message boundary.');
  return { after, existingIds: messages.filter((message) => recipientMatches(message, recipient)).map(({ ID }) => ID) };
}

export async function waitForMailToken(mailpit, email, {
  exclude = null, pattern = /#token=([^\s"'<>&]+)/, timeout = 90_000, boundary, matches = () => true, accept = () => true,
} = {}) {
  const recipient = email.toLowerCase();
  const deadline = Date.now() + timeout;
  const signal = AbortSignal.timeout(timeout);
  const checked = new Set(boundary?.existingIds);
  while (Date.now() < deadline) {
    const { messages } = await search(mailpit, recipient, signal);
    for (const message of messages) {
      if (checked.has(message.ID) || !recipientMatches(message, recipient) || !matches(message)
          || (boundary && !(Date.parse(message.Created) >= boundary.after))) continue;
      const url = new URL(`/api/v1/message/${encodeURIComponent(message.ID)}`, mailpit);
      const response = await fetch(url, { redirect: 'error', signal });
      if (response.status === 404) continue;
      if (!response.ok) throw new Error(`Mailpit message retrieval failed: HTTP ${response.status}`);
      const full = await response.json();
      checked.add(message.ID);
      const match = pattern.exec(`${full.Text ?? ''}\n${full.HTML ?? ''}`);
      if (!match) continue;
      const token = decodeURIComponent(match[1]);
      if (token !== exclude && await accept(token, signal)) return token;
    }
    const remaining = deadline - Date.now();
    if (remaining > 0) await new Promise((resolve) => setTimeout(resolve, Math.min(1000, remaining)));
  }
  throw new Error('No usable Mailpit link for the exact recipient and purpose.');
}

export function waitForVerificationToken(mailpit, email, options = {}) {
  return waitForMailToken(mailpit, email, {
    pattern: /verify-email\?token=([^\s"'<>&]+)/,
    timeout: 60_000,
    ...options,
  });
}
