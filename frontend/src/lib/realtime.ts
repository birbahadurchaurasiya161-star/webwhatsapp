import Echo from "laravel-echo";
import Pusher from "pusher-js";
import { api, ensureCsrfCookie } from "@/lib/api";

/**
 * Team Inbox real-time (Laravel Reverb, Pusher protocol)।
 * Config server देता है (/whatsapp/conversations → meta.realtime); private channel auth हमारी API से
 * (session + CSRF, membership + permission server पर जाँची जाती है)।
 */

export interface RealtimeConfig {
  enabled: boolean;
  channels: string[];
  key: string | null;
  host: string | null;
  port: number;
  scheme: string;
}

export interface InboxEvent {
  type: string;
  conversation_id: string;
  message_id?: number;
}

type EchoInstance = Echo<"reverb">;

let echo: EchoInstance | null = null;
let echoKey = "";

function connect(cfg: RealtimeConfig): EchoInstance {
  const key = `${cfg.key}|${cfg.host}|${cfg.port}|${cfg.scheme}`;
  if (echo && echoKey === key) return echo;
  echo?.disconnect();

  const tls = cfg.scheme === "https";
  echo = new Echo({
    broadcaster: "reverb",
    Pusher,
    key: cfg.key as string,
    wsHost: cfg.host ?? window.location.hostname,
    wsPort: cfg.port,
    wssPort: cfg.port,
    forceTLS: tls,
    enabledTransports: tls ? ["wss"] : ["ws"],
    authorizer: (channel: { name: string }) => ({
      authorize: (
        socketId: string,
        callback: (
          error: Error | null,
          data: { auth: string; channel_data?: string } | null,
        ) => void,
      ) => {
        ensureCsrfCookie()
          .then(() =>
            api.post<{ auth: string; channel_data?: string }>(
              "/broadcasting/auth",
              {
                socket_id: socketId,
                channel_name: channel.name,
              },
            ),
          )
          .then((res) => callback(null, res.data))
          .catch((error: Error) => callback(error, null));
      },
    }),
  });
  echoKey = key;
  return echo;
}

/** Channels सुनो; लौटाया function unsubscribe करता है। connected = WebSocket की हालत */
export function subscribeInbox(
  cfg: RealtimeConfig,
  onEvent: (e: InboxEvent) => void,
  onState?: (connected: boolean) => void,
): () => void {
  if (!cfg.enabled || !cfg.key || cfg.channels.length === 0) {
    onState?.(false);
    return () => {};
  }

  const instance = connect(cfg);
  for (const name of cfg.channels) {
    instance.private(name).listen(".inbox.updated", onEvent);
  }

  const pusher = (
    instance.connector as unknown as {
      pusher: {
        connection: {
          state: string;
          bind: (e: string, cb: (s: { current: string }) => void) => void;
          unbind: (e: string, cb: (s: { current: string }) => void) => void;
        };
      };
    }
  ).pusher;
  const handler = (s: { current: string }) =>
    onState?.(s.current === "connected");
  pusher.connection.bind("state_change", handler);
  onState?.(pusher.connection.state === "connected");

  return () => {
    pusher.connection.unbind("state_change", handler);
    for (const name of cfg.channels) instance.leave(name);
  };
}
