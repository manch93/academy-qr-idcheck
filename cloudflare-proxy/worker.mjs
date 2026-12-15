const ORIGIN = new URL("https://fineart.gt.tc");
const ORIGIN_PARENT = "gt.tc";
const NO_STORE = "private, no-store";
const CONNECTION_HEADERS = [
    "connection", "keep-alive", "proxy-authenticate", "proxy-authorization", "proxy-connection",
    "te", "trailer", "transfer-encoding", "upgrade",
];

function proxyHeaders(original) {
    const headers = new Headers(original);
    for (const name of (headers.get("connection") ?? "").split(",")) {
        if (/^[\w-]+$/.test(name.trim())) {
            headers.delete(name.trim());
        }
    }
    for (const name of CONNECTION_HEADERS) {
        headers.delete(name);
    }
    return headers;
}

function replaceAbsoluteOrigin(value, source, target) {
    if (!value || !/^(?:https?:\/\/|\/\/)/i.test(value.trim())) {
        return value;
    }
    try {
        const url = new URL(value, source);
        if (url.origin !== source.origin || url.username || url.password) {
            return value;
        }
        // A pathname beginning with two slashes stays a path on the fixed host.
        const destination = new URL(target.origin);
        destination.pathname = url.pathname;
        destination.search = url.search;
        destination.hash = url.hash;
        return destination.href;
    } catch {
        return value;
    }
}

function browserCookie(cookie) {
    const attributes = cookie.split(";");
    const parts = [attributes.shift()];
    for (const attribute of attributes) {
        const match = /^\s*domain\s*=\s*\.?([^\s]+)\s*$/i.exec(attribute);
        if (!match) {
            parts.push(attribute);
            continue;
        }
        const domain = match[1].toLowerCase();
        if (domain !== ORIGIN.hostname && domain !== ORIGIN_PARENT) {
            return null;
        }
        // Scope origin-domain cookies to this browser host, including when hosted under workers.dev.
    }
    return parts.join(";");
}

function upstreamHeaders(request, publicUrl) {
    const headers = proxyHeaders(request.headers);
    for (const name of ["host", "forwarded", "x-forwarded-host", "x-forwarded-port", "x-forwarded-proto"]) {
        headers.delete(name);
    }
    if (headers.get("origin") === publicUrl.origin) {
        headers.set("origin", ORIGIN.origin);
    }
    const referer = headers.get("referer");
    if (referer) {
        headers.set("referer", replaceAbsoluteOrigin(referer, publicUrl, ORIGIN));
    }
    return headers;
}

function browserResponse(response, publicUrl) {
    const headers = proxyHeaders(response.headers);
    headers.set("cache-control", NO_STORE);
    headers.delete("cdn-cache-control");
    headers.delete("cloudflare-cdn-cache-control");

    const location = headers.get("location");
    if (location) {
        headers.set("location", replaceAbsoluteOrigin(location, ORIGIN, publicUrl));
    }

    const cookies = typeof response.headers.getAll === "function"
        ? response.headers.getAll("Set-Cookie")
        : response.headers.getSetCookie();
    headers.delete("set-cookie");
    for (const cookie of cookies) {
        const scoped = browserCookie(cookie);
        if (scoped) {
            headers.append("set-cookie", scoped);
        }
    }

    const html = response.body && /^text\/html(?:\s*;|$)/i.test(headers.get("content-type") ?? "")
        && response.status !== 206;
    if (html) {
        for (const name of ["content-length", "etag", "content-md5", "content-digest", "digest"]) {
            headers.delete(name);
        }
    }
    const result = new Response(response.body, {
        status: response.status,
        statusText: response.statusText,
        headers,
    });
    if (!html) {
        return result;
    }

    const attributes = ["href", "src", "action", "formaction", "poster"];
    let script = "";
    return new HTMLRewriter()
        .on("*", {
            element(element) {
                for (const name of attributes) {
                    const original = element.getAttribute(name);
                    const rewritten = replaceAbsoluteOrigin(original, ORIGIN, publicUrl);
                    if (original !== rewritten) {
                        element.setAttribute(name, rewritten);
                    }
                }
            },
        })
        .on("script:not([src])", {
            text(chunk) {
                script += chunk.text;
                if (!chunk.lastInTextNode) {
                    chunk.remove();
                    return;
                }

                // InfinityFree redirects with script after its browser check.
                const nextScript = script.replace(
                    /(\blocation\.href\s*=\s*)(["'])(https?:\/\/[^"'\r\n]+)\2/g,
                    (assignment, prefix, quote, url) => {
                        const forwarded = replaceAbsoluteOrigin(url, ORIGIN, publicUrl);
                        return forwarded === url ? assignment : `${prefix}${quote}${forwarded}${quote}`;
                    },
                );
                chunk.replace(nextScript, { html: true });
                script = "";
            },
        })
        .transform(result);
}

export default {
    async fetch(request) {
        const publicUrl = new URL(request.url);
        if (publicUrl.protocol === "http:") {
            publicUrl.protocol = "https:";
            return new Response(null, { status: 308, headers: { location: publicUrl.href, "cache-control": NO_STORE } });
        }

        const upstreamUrl = new URL(ORIGIN);
        upstreamUrl.pathname = publicUrl.pathname;
        upstreamUrl.search = publicUrl.search;
        try {
            const response = await fetch(upstreamUrl, {
                method: request.method,
                headers: upstreamHeaders(request, publicUrl),
                body: request.body,
                redirect: "manual",
                cache: "no-store",
            });
            return browserResponse(response, publicUrl);
        } catch {
            console.error("Academy origin request failed");
            return new Response("The Academy website is temporarily unavailable.", {
                status: 502,
                headers: { "cache-control": NO_STORE, "content-type": "text/plain; charset=utf-8" },
            });
        }
    },
};
