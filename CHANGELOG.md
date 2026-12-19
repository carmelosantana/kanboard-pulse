# Changelog

## 1.3.0 — Unreleased

- Add the `pulse_activity` MCP tool: agents can read one person's activity, or everyone's in a project they manage, between two dates. It needs McpServer 0.7.0.

## 1.2.0 — 2026-12-11

- List Pulse in Harbor's app launcher, with a heartbeat icon.

## 1.1.0 — 2026-11-30

- Heatmaps and legends follow Harbor’s chart palette when available, with colour fallbacks for standalone use.
- Recommends Harbor 2.4.0 for chart colours 6–8.
- Load Pulse’s stylesheet and script only on heatmap pages.

## 1.0.0 — 2026-11-18

- First release: a GitHub-style 12-month activity heatmap per person, built on the fly from core's
  project activity, subtask timers and (with TimeReport) manually entered time. No tables of its own.
- Your Activity page (dashboard sidebar and avatar menu): your graph plus your agents' (with Agents),
  with a project filter. Admins get a person picker.
- Project "Activity heatmap" (project menu) for managers and admins: one graph per person active in
  that project, counting only that project.
- Colour by person, type or project, with a legend that follows the mode; a year total under each
  graph (events and hours logged); per-day breakdown on hover and keyboard focus; only the graph
  scrolls at phone width; ShadcnTheme light and dark tokens.
- Keyboard grid navigation: one tab stop per graph, arrow keys move by day and week, Home/End jump to
  the ends, Escape closes the tooltip.
- `pulse:sources` hook for other plugins to add activity types (for example git commits).
