# Nexora Control Center 9.0
Read-only superadmin endpoint, including when community flags are off. No file paths, credentials, email addresses or access tokens are returned. Usage counts come from creator upload records, not physical bucket measurements. Accepted files are counted once; active reservations are separate. Expired reservations are reported as declared sizes, not confirmed objects. Quota is fixed at 20 files / 300 MiB in this version, not editable. No deletion or writes are performed.
## Pre-release checklist
1. Run frontend npm ci, node tests, lint and Quasar build on the development branch.
2. Run Laravel tests in SQLite memory (no production credentials); also verify PostgreSQL compatibility on isolated test DB.
3. Confirm route guards in src/router/index.js and routes/sensaciones.php.
4. Confirm Viti login, role redirects, /panel, public Nexora gallery, admin pages and disabled community behavior.
5. In isolated R2 storage, verify signed size/type, CORS, upload finish retry, private review and rejection. Configure an explicit lifecycle rule only for nexora/community/cloud-incoming/ after verifying isolation; no automatic purge of staged or accepted material.
6. Review retention, malware screening, permission records and release flags. Do not merge main or deploy production until acceptance.
