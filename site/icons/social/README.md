# Social icons

One SVG per network the footer knows (`VE_SOCIAL_NETWORKS` in
`site/lib/chrome.php`). Simple line icons on a 24 px grid, drawn with
`currentColor`, inlined into the page so they follow the footer colour.
Replace a file with a project's own icon at any time; keep `aria-hidden="true"`
on the `<svg>` (the network name is the link's accessible name).
