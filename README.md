# Church Management System: Archdiocese of Kota Kinabalu

Final Year Project, Bachelor of Computer Science (Software Engineering), Universiti Malaysia Sabah (UMS).

**Status:** testing and evaluation. This is a local development version, not a verified production deployment.

A web-based system that centralises church announcements, bulletins, catechesis, donations and parish information, with separate administration for each church.

## Problem

Announcements, bulletins and parish information are spread across notice boards, printed bulletins, spreadsheets and messaging apps. This project brings selected parts of that into one web application with role-based administration.

## Roles

| Role | Purpose |
| --- | --- |
| Super administrator | System-wide administration (`super_admin`) |
| Church administrator | Manages the information of an assigned church (`church_admin`) |
| Parishioner / public user | Views public information; registered users have accounts |

**Event organizer** is not a fourth role. A church administrator can make a public user the organizer of one event (`event_organizers` table). The user keeps the `user` role and gets, for that event only, the participant list, QR check-in and chat moderation. Access is checked per event on every request (`includes/event_access.php`) and can be revoked at any time.

**Catechesis teacher** (teacher, catechist or course facilitator) is not a role either. A church administrator assigns a verified parishioner to one or more catechesis programmes of their parish (`catechesis_teachers` table) and ticks what they may do: take attendance, manage class sessions, update progress, manage lesson materials (add lessons, upload handouts, publish; they may delete only lessons they added). The user keeps the `user` role, sees "My Teaching Programs" on their home page and works in `catechesis-teach.php` for those programmes only. Access is checked per programme on every request (`includes/catechesis_access.php`).

**Priest** is not a role either. A church administrator may link a priest (`church_priests`) to an existing verified parishioner account. The priest then signs in as a normal user to accept or decline their own assignments and share their location (`priest-portal.php`). Access is checked on every request (`includes/priest_helpers.php`).

## Modules in the code

These modules exist in the repository. Their test status is recorded in the Testing section; none has been formally tested yet.

- Announcements, with optional AI-assisted drafting
- Bulletin Builder: weekly bulletin from announcements, Masses and events; printable A4 page (Save as PDF)
- Catechesis: programmes, enrolment, lesson materials, attendance
- Catechesis teachers: per-programme teacher assignment, class dates from the programme schedule, attendance (present / absent / excused) taken manually, by scanning a student's QR, by participants scanning a session QR, or per partner for couples; progress, history and an audit trail of corrections
- Priest assignments for pastoral requests (house blessing, sick visit, funeral, counselling): leave, overlapping bookings and distance are checked on the server; accept or decline by the priest, or a WhatsApp reply recorded by the admin; "Needs Reassignment" when a priest declines or records leave; requesters see their status and confirmed time
- Intelligent Church Assistant for Church Admins: questions such as "Who is the nearest priest who can do this house blessing now?" are read by AI, checked by the same server-side scheduling, and explained by AI. No coordinates, addresses, names or notes are sent to the AI, and it works without the AI provider (`includes/priest_ai.php`)
- Sacrament information and deadlines; pastoral services; Mass times
- Church directory and church details
- Events, registrations and reminders
- Event organizers (assigned per event by a church administrator)
- Event community chat: a private chat per event for registered participants, organizers and the parish team; official announcements, pinned messages, moderation (hiding messages), unread counts (remembered by the browser), read-only after the event
- Donations with receipt upload and administrator review; weekly collections
- Church Assistant chatbot
- Email verification and password reset using 6-digit OTP codes
- Administrator invitations
- Site content and reports

## Technology

PHP (plain PHP with shared includes, no framework), MySQL, HTML, CSS, JavaScript. XAMPP for local development. Git and GitHub.
AI features call the Google Gemini API (Church Assistant and announcement drafting) and the Groq API (announcement drafting). Email is sent through the settings in `config/mail.php`.

## Structure

```
/                 public and parishioner pages
churchadmin/      church administrator pages
superadmin/       super administrator pages
includes/         shared helpers (auth, mail, env loading, AI, per-module helpers)
config/           db.example.php, mail.example.php (copy and fill in locally)
database/         schema.sql (the 25 tables), migrate_to_dictionary.sql, parish data and seed scripts
uploads/          user uploads (git-ignored; no user files are committed)
```

## Run locally

1. Install XAMPP (Apache, PHP, MySQL) and Git.
2. Clone into `htdocs` with `git clone https://github.com/abigailsadom1903/church-management-system-for-the-archdiocese-of-kota-kinabalu.git`.
3. Copy `config/db.example.php` to `config/db.php` and `config/mail.example.php` to `config/mail.php`. Fill in your own local values (`DB_HOST`, `DB_NAME`, `DB_USER`, `DB_PASS` and your mail settings). Both files are git-ignored.
4. Copy `.env.example` to `.env`. Set `GEMINI_API_KEY` and `GROQ_API_KEY` with your own keys if you want the AI features. `.env` is git-ignored. Never commit it.
5. Import `database/schema.sql` (it creates the `church_management_system` database). It contains the 25 tables of the data dictionary (report Chapter 4.7, Tables 4.11 to 4.35) and nothing else, with sample churches and accounts.
   A database made before this layout is converted with `mysql -u root < database/migrate_to_dictionary.sql` (back it up first). It keeps the data and drops the old tables.
6. Optional data: the real parish details (`church_details.sql`, `church_history.sql`, `church_coordinates.sql`), Sunday Mass times (`mass_times.sql`), `demo_user.sql` and the `seed_*.php` scripts. The demo accounts are for local testing only. Change or remove them before any real use. Demo data for priest assignments: `php database/seed_priest_demo.php` (remove with `--remove`).
7. Not in the database: the About Us text and the Home page figures are saved in `uploads/site/site-data.json` (blocked from the web), and chat read markers are kept in the browser.
8. Open `http://localhost/<folder-name>/`.

## Testing

**Automated:** `php tests/event_organizers_test.php` (Apache and MySQL running) checks the event-organizer permissions and the event chat. It signs in through `login.php` as each kind of user and calls the real pages, including hand-made requests that should be refused. It creates temporary `ZZTEST` data and deletes it afterwards. Last run: 12 December 2026, local XAMPP, 63 passed, 0 failed.

`php tests/event_chat_test.php` checks the event chat the same way: who can access it, posting, escaping, CSRF, flood control, announcements, pins, unread counts and read-only mode after the event. Last run: 12 December 2026, local XAMPP, 58 passed, 0 failed.

`php tests/catechesis_teachers_test.php` checks catechesis teachers: assignment and revocation by the church administrator, what an assigned teacher, a view-only teacher and an ordinary user can and cannot do, IDOR attempts across programmes and parishes, safeguarding of children's data, sessions, every attendance method, progress, lesson uploads and the audit trail. Last run: 12 December 2026, local XAMPP, 123 passed, 0 failed. Shared test helpers are in `tests/lib.php`.

`php tests/priest_assignment_test.php` checks priest assignments: leave, overlapping bookings, the suggested priest, distance from confirmed bookings, accept and decline, WhatsApp confirmation, reassignment after leave (completed bookings kept), the weekly timetable, what admins, priests and requesters may see, and the assistant (with the AI provider switched off, and through the real endpoint, checking that nothing private is sent). Last run: 12 December 2026, local XAMPP, 54 passed, 0 failed.

`php tests/dictionary_tables_test.php` checks that the database has exactly the 25 tables of the data dictionary, and the features built on the merged tables: announcements and bulletins, donations and weekly collections, email codes for verification and password reset, sacrament dates, the church history and the site settings file. Last run: 12 December 2026, local XAMPP, 47 passed, 0 failed.

`php tests/smoke_pages_test.php` opens every page as a visitor, a parishioner, a Church Admin and the Super Admin and fails on any PHP or database error. Last run: 12 December 2026, local XAMPP, 86 passed, 0 failed.

The cases below are **planned, not executed**. Results will be added only after they are run.

Planned test types: functional, form validation, boundary-value, role-based access, integration (for example announcement to bulletin), regression, and a System Usability Scale (SUS) evaluation.

| ID | Feature | Preconditions | Steps | Test data | Expected result | Actual result | Status |
| --- | --- | --- | --- | --- | --- | --- | --- |
| TC-AUTH-01 | Login | Valid church-admin account | Open login, submit credentials | Valid email and password | Redirected to church-admin dashboard | | Planned |
| TC-AUTH-02 | Login | Account exists | Submit wrong password | Valid email, wrong password | Error shown; no session created | | Planned |
| TC-AUTH-03 | OTP verification | Registration submitted | Enter an expired code | Code older than its expiry | Code rejected; resend offered | | Planned |
| TC-RBAC-01 | Access control | Logged in as church admin | Open a `/superadmin` URL directly | n/a | Access denied or redirected | | Planned |
| TC-RBAC-02 | Access control | Church admin of Church A | Try to edit Church B's announcement | Church B record ID | Action refused | | Planned |
| TC-RBAC-03 | Access control | Not logged in | Open a dashboard URL | n/a | Redirected to login | | Planned |
| TC-ANN-01 | Announcements | Church admin logged in | Create announcement | Valid title and body | Saved and listed | | Planned |
| TC-ANN-02 | Announcements | Church admin logged in | Submit with empty title | Empty title | Validation message; nothing saved | | Planned |
| TC-ANN-03 | Announcements (boundary) | Church admin logged in | Submit title at, and one over, the maximum length | Length N and N+1 | N accepted; N+1 rejected | | Planned |
| TC-DON-01 | Donation upload | Logged-in user | Upload a disallowed file type | `.exe` renamed `.png` | Upload rejected | | Planned |
| TC-DON-02 | Donation upload (boundary) | Logged-in user | Upload a file above the size limit | File over limit | Rejected with message | | Planned |
| TC-BUL-01 | Bulletin Builder | Announcements and events exist | Generate the weekly bulletin | Current week | Bulletin lists the week's items | | Planned |

Defects will be recorded here once they have been reproduced. Suspected risks will be kept in a separate list.

## Limitations

- Local development version; deployment has not been verified.
- Automated tests cover only the event-organizer, event-chat, catechesis-teacher and priest-assignment features; no other executed test results or SUS scores yet.
- The database import order is not yet documented as a single verified sequence.
- No ERD or screenshots in the repository yet.

## Future improvements

- Automated tests for authentication, access control and upload validation
- A single verified database setup script
- ERD and screenshots using sample data only
- Production deployment with HTTPS, backups and monitoring
- Accessibility and mobile review

## AI assistance

Parts of this codebase were developed with AI coding assistance (some commit messages show a co-author line). The author is responsible for understanding and testing the code.

## Author

Abigail Alau R. Sadom, Software Engineering, Faculty of Computing and Informatics, UMS.
Developed for academic purposes as a Final Year Project.
