# Integration candidate 9.1
The backend development workflow runs PHP syntax validation and Nexora feature tests with SQLite in-memory, local fake storage fixtures and community flags disabled by default. The cloud header test is explicitly run because the existing phpunit.xml lists only Feature. No production secrets or real provider operations are required. The route-contract test checks that administrator endpoints retain Sanctum and superadmin middleware.

Frontend counterpart: alexby2g/viti-frontend branch sensaciones-video-lab-67-dev.
A passing CI does not establish R2 compatibility, browser login or PostgreSQL migrations. Before production, verify against an isolated PostgreSQL database and a test bucket, and test Viti role redirects. No main merge or production deployment.
