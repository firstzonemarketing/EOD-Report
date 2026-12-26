# Local verification

The existing Next.js interface was tested against Laravel 12 with a disposable XAMPP MariaDB 10.4 instance. The local test account and fixtures were kept separate from existing XAMPP databases.

| Check | Result |
| --- | --- |
| Frontend domain tests and TypeScript | Passed |
| Laravel feature tests | 2 passed, 21 assertions |
| Production static export | Passed. The build ensures that the Windows export contains the root entry page. |
| HTTP workflow against MariaDB | Passed. Covered username sign-in, session handling, CSRF, CORS, records, pagination and filtering, weekly decisions and locks. |
| Attachment API | Passed PNG upload and retrieval, WebM replacement and retrieval, rejection of an unsupported file type, and deletion. |
| Chrome with the exported frontend | Passed sign-in, session restoration, admin navigation, project search and logout. Checked 1440, 768 and 390 pixel viewports with no page errors during the test. |
| Frontend production dependency audit | npm reported zero vulnerabilities after the PostCSS update. |

Composer reported security advisories against Laravel 12.76.0, the newest Laravel 12 release returned by Packagist in this check. Review the reported ranges and current vendor guidance before production deployment. The workflow checks used a disposable test account. First Zone Marketing was provisioned separately in a clean local MariaDB database.
The First Zone Marketing administrator signed in through Chrome at http://localhost:8001 and retrieved the seeded week-start setting from its own database.
