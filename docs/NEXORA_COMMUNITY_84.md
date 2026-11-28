# Nexora Community 8.4

Development only. Feature flag NEXORA_COMMUNITY_ENABLED is false by default.
Apply the additive migration only against an isolated test database, after confirming the connection. Existing audiovisual tables and Viti are unchanged.

Run with SQLite in memory: `APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: php artisan test --filter=NexoraCommunityTest`.

Enable the flag only after validating the moderation workflow, abuse controls, contact privacy and a retention/deletion procedure. The public directory exposes approved text entries only. The private email is accessible only to superadmins. Approval means visibility of title, artist name and description, not verification of identity or copyright. Files and full creator accounts are not part of this version.
