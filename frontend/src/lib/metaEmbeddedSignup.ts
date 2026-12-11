/**
 * Meta WhatsApp Embedded Signup (official Facebook JS SDK popup).
 *
 * Flow: FB.login({ config_id, response_type: "code" }) → customer picks / creates
 * their business portfolio, WABA and number inside Meta's popup → we get
 *   - a one-time `code` (FB.login callback, valid ~30 s) and
 *   - session info { waba_id, phone_number_id } (window.postMessage from facebook.com).
 * Both go to our backend, which exchanges the code server-side (app secret never
 * reaches the browser) and checks the ids against the token's granted assets.
 */

export interface EmbeddedSignupResult {
  code: string;
  waba_id?: string;
  phone_number_id?: string;
}

export class EmbeddedSignupCancelled extends Error {}

interface FbAuthResponse {
  authResponse?: { code?: string } | null;
  status?: string;
}

interface FbSdk {
  init(options: {
    appId: string;
    version: string;
    xfbml?: boolean;
    autoLogAppEvents?: boolean;
  }): void;
  login(
    callback: (response: FbAuthResponse) => void,
    options: Record<string, unknown>,
  ): void;
}

declare global {
  interface Window {
    FB?: FbSdk;
    fbAsyncInit?: () => void;
  }
}

const SDK_URL = "https://connect.facebook.net/en_US/sdk.js";
let sdkPromise: Promise<FbSdk> | null = null;
let initialisedFor: string | null = null;

function loadSdk(): Promise<FbSdk> {
  if (window.FB) return Promise.resolve(window.FB);
  if (sdkPromise) return sdkPromise;

  sdkPromise = new Promise<FbSdk>((resolve, reject) => {
    const script = document.createElement("script");
    script.src = SDK_URL;
    script.async = true;
    script.defer = true;
    script.crossOrigin = "anonymous";
    script.onload = () =>
      window.FB
        ? resolve(window.FB)
        : reject(new Error("Facebook sign-in could not start."));
    script.onerror = () => {
      sdkPromise = null;
      reject(
        new Error(
          "Could not load Facebook sign-in. Check your connection or ad blocker and try again.",
        ),
      );
    };
    document.body.appendChild(script);
  });

  return sdkPromise;
}

function isFacebookOrigin(origin: string): boolean {
  try {
    const host = new URL(origin).hostname;
    return host === "facebook.com" || host.endsWith(".facebook.com");
  } catch {
    return false;
  }
}

export async function startEmbeddedSignup(options: {
  appId: string;
  configId: string;
  graphVersion: string;
}): Promise<EmbeddedSignupResult> {
  const FB = await loadSdk();
  if (initialisedFor !== options.appId) {
    FB.init({
      appId: options.appId,
      version: options.graphVersion,
      xfbml: false,
      autoLogAppEvents: false,
    });
    initialisedFor = options.appId;
  }

  let session: { waba_id?: string; phone_number_id?: string } = {};
  let cancelledAt: string | null = null;
  let sessionArrived: () => void = () => {};
  const sessionReady = new Promise<void>((r) => (sessionArrived = r));

  const onMessage = (event: MessageEvent) => {
    if (!isFacebookOrigin(event.origin) || typeof event.data !== "string")
      return;
    try {
      const msg = JSON.parse(event.data) as {
        type?: string;
        event?: string;
        data?: Record<string, unknown>;
      };
      if (msg.type !== "WA_EMBEDDED_SIGNUP") return;
      if (msg.event?.startsWith("FINISH")) {
        const str = (v: unknown) =>
          typeof v === "string" && /^\d{5,25}$/.test(v) ? v : undefined;
        session = {
          waba_id: str(msg.data?.waba_id),
          phone_number_id: str(msg.data?.phone_number_id),
        };
        sessionArrived();
      } else if (msg.event === "CANCEL") {
        cancelledAt =
          typeof msg.data?.current_step === "string"
            ? msg.data.current_step
            : "unknown";
        sessionArrived();
      } else if (msg.event === "ERROR") {
        sessionArrived();
      }
    } catch {
      // Not JSON — other Facebook SDK messages
    }
  };
  window.addEventListener("message", onMessage);

  try {
    const code = await new Promise<string>((resolve, reject) => {
      FB.login(
        (response) => {
          const c = response.authResponse?.code;
          if (c) resolve(c);
          else
            reject(
              new EmbeddedSignupCancelled(
                "WhatsApp sign-up was closed before it finished.",
              ),
            );
        },
        {
          config_id: options.configId,
          response_type: "code",
          override_default_response_type: true,
          extras: { setup: {}, sessionInfoVersion: "3" },
        },
      );
    });

    // Session info usually arrives before the callback; wait briefly if not.
    await Promise.race([sessionReady, new Promise((r) => setTimeout(r, 3000))]);
    if (cancelledAt) {
      throw new EmbeddedSignupCancelled(
        "WhatsApp sign-up was cancelled before it finished.",
      );
    }

    return { code, ...session };
  } finally {
    window.removeEventListener("message", onMessage);
  }
}
