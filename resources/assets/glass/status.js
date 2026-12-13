// heimdall-gusgato 0.9.0: refresh the tile status dots once a minute.
// The server does the checking; this only reads GET /status and never
// contacts the apps. Labels are written with textContent and title.

const POLL_MS = 60 * 1000;
const STATES = ["up", "down", "unknown"];

export default function initStatus() {
  if (!document.querySelector("[data-status-id]")) return;
  const base =
    document.querySelector("base")?.href || `${window.location.origin}/`;
  const url = new URL("status", base).href;

  const apply = (statuses) => {
    document.querySelectorAll("[data-status-id]").forEach((dot) => {
      const status = statuses[dot.dataset.statusId];
      if (!status || !STATES.includes(status.state)) return;
      STATES.forEach((s) =>
        dot.classList.toggle(`is-${s}`, s === status.state)
      );
      dot.title = status.label;
      const label = dot.querySelector(".sr-only");
      if (label) label.textContent = status.label;
    });
  };

  const poll = async () => {
    if (document.hidden) return;
    try {
      const response = await fetch(url, {
        headers: { Accept: "application/json" },
        credentials: "same-origin",
        redirect: "error",
      });
      if (!response.ok) return;
      const body = await response.json();
      if (body && typeof body.statuses === "object") apply(body.statuses);
    } catch (error) {
      // Offline or signed out: keep the dots as they are.
    }
  };

  setInterval(poll, POLL_MS);
  document.addEventListener("visibilitychange", () => {
    if (!document.hidden) poll();
  });
}
