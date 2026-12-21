const origin = "https://hub.example.org"
const mirror = "https://lite-tracker.example.workers.dev"

export default {
    async fetch(request) {
        const { origin: from, pathname, search } = new URL(request.url)
        if (from !== mirror || new URL(origin).origin === mirror) return new Response("Check mirror URL", { status: 421 })
        const health = pathname === "/health"
        const path = health ? "/api.php" : pathname
        const page = path === "/" || path === "/index.php"
        if (!page && !["/api.php", "/read.php", "/style.css"].includes(path))
            return new Response("Not found", { status: 404 })

        const method = request.method
        const allowed = page || path === "/api.php" ? ["GET", "HEAD", "POST"] : ["GET", "HEAD"]
        if (!allowed.includes(method) || (health && method !== "GET"))
            return new Response("Method not allowed", { status: 405 })
        if (Number(request.headers.get("Content-Length")) > 6144)
            return new Response("Request too large", { status: 413 })

        const headers = new Headers({ "X-LiteTracker-Mirror": mirror })
        for (const name of ["Accept", "Accept-Language", "User-Agent", "Content-Type"]) {
            if (request.headers.has(name)) headers.set(name, request.headers.get(name))
        }
        if (page && request.headers.has("Cookie")) headers.set("Cookie", request.headers.get("Cookie"))

        try {
            const response = await fetch(origin + path + (health ? "" : search), {
                method, headers, body: request.body, redirect: "manual", cache: "no-store"
            })
            if (!health) return response
            const status = response.status
            const php = response.headers.get("X-LiteTracker-Origin") === "1"
            const configured = response.headers.get("X-LiteTracker-Base") === "mirror"
            const ok = status === 405 && php && configured
            if (response.body) await response.body.cancel()
            return Response.json({ ok, status, php, configured }, {
                status: ok ? 200 : 503, headers: { "Cache-Control": "no-store" }
            })
        } catch {
            return new Response("Could not connect to LiteHost", { status: 502 })
        }
    }
}
