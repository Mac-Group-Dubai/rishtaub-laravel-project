// Realtime for the Laravel API (Reverb). Replaces supabase.channel(...) in lib/db.ts, AppLayout.tsx and Messages.tsx.
// Install: npm i laravel-echo pusher-js
import Echo from "laravel-echo";
import Pusher from "pusher-js";

(window as unknown as { Pusher: typeof Pusher }).Pusher = Pusher;

const API = (import.meta.env.VITE_API_URL as string).replace(/\/$/, "");

// eslint-disable-next-line @typescript-eslint/no-explicit-any
let echo: Echo<any> | null = null;
let echoToken: string | null = null;

/** One shared connection per login token. Call disconnectRealtime() on logout. */
// eslint-disable-next-line @typescript-eslint/no-explicit-any
export function getEcho(token: string): Echo<any> {
  if (echo && echoToken === token) return echo;
  echo?.disconnect();

  const scheme = (import.meta.env.VITE_REVERB_SCHEME as string | undefined) ?? "http";
  echoToken = token;
  echo = new Echo({
    broadcaster: "reverb",
    key: import.meta.env.VITE_REVERB_APP_KEY,
    wsHost: import.meta.env.VITE_REVERB_HOST,
    wsPort: Number(import.meta.env.VITE_REVERB_PORT ?? 8080),
    wssPort: Number(import.meta.env.VITE_REVERB_PORT ?? 443),
    forceTLS: scheme === "https",
    enabledTransports: ["ws", "wss"],
    authEndpoint: `${API}/api/v1/broadcasting/auth`,
    auth: { headers: { Authorization: `Bearer ${token}`, Accept: "application/json" } },
  });
  return echo;
}

export function disconnectRealtime() {
  echo?.disconnect();
  echo = null;
  echoToken = null;
}

type Row = Record<string, unknown>;

/** Same arguments as the old Supabase version in lib/db.ts. Returns an unsubscribe function. */
export function subscribeConversation(
  token: string,
  conversationId: string,
  handlers: {
    onMessage?: (payload: { new: Row; eventType: string }) => void;
    onReadState?: () => void;
    onBlock?: () => void;
  },
) {
  const name = `conversation.${conversationId}`;
  const channel = getEcho(token).private(name);

  channel
    .listen(".message.created", (m: Row) => handlers.onMessage?.({ new: m, eventType: "INSERT" }))
    .listen(".message.updated", (m: Row) => handlers.onMessage?.({ new: m, eventType: "UPDATE" }))
    // a removed message arrives with deleted_at set, like a soft delete
    .listen(".message.deleted", (m: Row) => handlers.onMessage?.({ new: m, eventType: "UPDATE" }))
    .listen(".read.updated", () => handlers.onReadState?.())
    .listen(".block.changed", () => handlers.onBlock?.());

  return () => getEcho(token).leave(name);
}

/** Header bell: call onMessage with the sender id of a new message, onInterest when an interest arrives or is answered. */
export function subscribeNotifications(
  token: string,
  userId: string,
  handlers: { onMessage?: (senderId: string) => void; onInterest?: () => void },
) {
  const name = `user.${userId}`;

  getEcho(token)
    .private(name)
    .listen(".message.created", (m: Row) => handlers.onMessage?.(String(m.sender_id)))
    .listen(".interest.created", () => handlers.onInterest?.())
    .listen(".interest.updated", () => handlers.onInterest?.());

  return () => getEcho(token).leave(name);
}

/** Who is online. onChange gets the set of user ids. */
export function trackPresence(token: string, onChange: (online: Set<string>) => void) {
  const ids = new Set<string>();
  const emit = () => onChange(new Set(ids));

  getEcho(token)
    .join("online")
    .here((users: { id: string }[]) => { ids.clear(); users.forEach((u) => ids.add(u.id)); emit(); })
    .joining((u: { id: string }) => { ids.add(u.id); emit(); })
    .leaving((u: { id: string }) => { ids.delete(u.id); emit(); });

  return () => getEcho(token).leave("online");
}
