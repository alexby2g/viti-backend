# Release validation — baseline comparison

The initial Nexora PostgreSQL schema job and the existing Viti backup/restore drill succeeded (run 46227233894 and 46227233890 respectively). The isolated Nexora job could not install Composer dependencies on PHP 8.3: Symfony 8.1 requires at least 8.4.1. Align CI with the existing Render PHP 8.4 runtime.

The existing Viti feature suite reported 18 failures and 236 warnings. Several tests expect public commercial request endpoints to work, but the pre-Nexora main routes already return HTTP 403 intentionally. The route file is unchanged by Nexora. Do not reopen those routes or weaken assertions merely to pass tests. The baseline job checks the exact previous main commit eae88fb0bb585a2be48968ae7d057866a2caec4d in SQLite memory to identify inherited failures versus regressions. All failure statuses remain visible. The real production backup has not been verified. No merge or production migrations until review.
