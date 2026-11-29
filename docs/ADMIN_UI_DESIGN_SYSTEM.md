# GistKora administration UI

The web panel uses Filament components, Livewire and Filament’s bundled chart renderer. It serves a panel-specific stylesheet at `public/css/admin-panel.css`. The text name and neutral blue accent are provisional. Set `ADMIN_ACCENT_COLOR` to an approved six-digit hex value when branding is ready and recheck contrast. Operator initials are generated locally.

## Design tokens

| Token | Light | Dark | Use |
| --- | --- | --- | --- |
| Canvas | `#f4f6fa` | `#101725` | Panel background |
| Surface | `#ffffff` | `#182132` | Cards, tables and header |
| Border | `#dce3ed` | `#34425a` | Component boundaries |
| Text | `#18243a` | `#edf2fa` | Main copy |
| Muted | `#47566e` | `#b5c1d4` | Dates, descriptions and labels |
| Focus | `#2f60bc` | `#9cb9ff` | Keyboard focus and links |

Use the panel’s bundled Inter, tabular figures for metrics, a 0.75rem panel radius and subtle shadow. Use green for success or availability, amber for pending review, red for restrictions and failure, blue for information, and grey for inactive states. Always include a text label.

## Components

- `admin.overview` composes filter inputs, metric groups, chart widgets and grouped health cards. Activity charts use 7, 30 or 90 calendar days. All-time registration totals keep charts at 90 days.
- `admin.table` and `admin.filters` provide labelled search and controls, contained table scrolling, status badges, result counts, loading messages and Filament action menus. Existing confirmation and validation flows remain in Filament.
- The role matrix renders actual permissions. The case workspace uses structured sections for triage, timeline, decisions and appeals, and requests confidential evidence through the audited workflow.
- Desktop navigation collapses to labelled icon controls and tooltips. On mobile, use the Filament drawer and vertically stacked filters. Tables scroll within their own region. Cards reflow with available width.
- Use visible focus and reduced-motion styles. Charts provide assistive text and a labelled empty state. Filament handles theme switching, menus and dialogs. This targets WCAG 2.2 AA practices and has not undergone a formal audit. [WCAG 2.2](https://www.w3.org/TR/WCAG22/)

Navigation groups are Overview, Platform management, Safety and moderation, Administration, and Operations. The panel continues to check role grants, record scope and current session on the server. [Filament chart widgets](https://filamentphp.com/docs/5.x/widgets/charts)
