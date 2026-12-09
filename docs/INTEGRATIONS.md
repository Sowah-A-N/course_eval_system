# Connecting to Other University Systems — Decision Document (3.5)

**Status:** for decision. Nothing in this document has been built.
**Purpose:** decide which RMU systems the Course Evaluation System (CES) should
connect to, in what order, and how, before any integration code is written.

---

## 1. Where things stand today

CES runs on its own. Everything it knows comes from people typing it in or
uploading a spreadsheet.

| What CES needs | Where it comes from today | Who does the work |
|---|---|---|
| Students (name, ID, department, level, class) | Secretary/Admin upload a CSV or Excel file, or add one at a time | Secretaries, every intake |
| Lecturers | Same, via upload or single entry | Secretaries |
| Courses and who teaches them | Upload or single entry; lecturer assigned per course per semester | Secretaries / HODs |
| Which courses a student must evaluate | **Worked out by CES**: courses in the student's department and level (or the seminar's audience/attendee list) | Automatic, but see the gap below |
| Semester dates and evaluation window | Admin types them in | Admin |
| Sign-in | CES's own usernames and passwords; starting password emailed | Every user keeps a separate password |
| Email | CES sends through the university's mail server (PHPMailer + SMTP, see `MAIL_SETUP.md`) | Already connected |
| Results leaving CES | Excel/CSV downloads from every report (3.4b) | Whoever needs them |

**The main gap.** CES guesses who takes a course from department + level. A
student repeating a course, taking an elective from another department, or on
a non-standard programme is either asked to evaluate the wrong courses or never
asked about the right ones. Only the university's registration records know the
truth. This affects response rates and every percentage in the reports.

---

## 2. Ground rules for any connection

These apply whatever is chosen below.

1. **Anonymity is not negotiable.** Information may flow **into** CES (who exists,
   who is registered for what). What students answered may **never** flow out at
   individual level. Only the same summaries the reports already show (≥5
   responses) may leave CES.
2. **CES must keep working if the other system is down.** A connection fills or
   refreshes CES's own tables; CES never depends on a live call to another system
   while a student is evaluating.
3. **Read-only toward university systems.** CES reads from them; it never writes
   into the student records, HR or finance systems.
4. **Fits the current server.** Production runs PHP 7.x and MariaDB 5.5. Anything
   needing a newer platform, extra servers or paid middleware is a separate,
   larger decision.
5. **Every import is logged** in the audit log (what came in, how many rows, who
   or what ran it), like report downloads are today.

---

## 3. Candidate connections

Each is rated on **value** (how much manual work or error it removes) and
**effort**, assuming RMU IT can provide what is listed under "Needs from RMU".

### 3.1 Student records / course registration — *highest value*

- **What it gives CES:** the real list of students, and exactly which courses
  each student is registered for each semester.
- **Fixes:** wrong or missing course lists (carry-overs, electives), accurate
  response-rate denominators, no more student upload spreadsheets.
- **Needs from RMU:** the name of the records system; a nightly/weekly export
  file **or** a read-only API/database view with student ID, name, programme,
  department, level, class, status, and registrations (student ID + course code +
  year + semester).
- **Effort:** medium. CES would need a `course_registrations` table and the
  eligibility check (`includes/eligibility.php`) would prefer registrations when
  they exist and fall back to department + level when they do not.
- **Value:** high.

### 3.2 University sign-in (single sign-on) — *high value for users*

- **What it gives CES:** students and staff use their existing RMU account
  (e.g. Microsoft 365 or Google Workspace, whichever RMU uses for `@rmu.edu.gh`).
- **Fixes:** no separate password to forget, no emailed starting passwords, fewer
  reset requests; leavers lose access automatically when IT disables them.
- **Needs from RMU:** which identity provider RMU uses; IT to register CES as an
  application (OAuth/OpenID Connect or SAML) and share the client ID/secret.
- **Effort:** medium. Local passwords stay as a fallback for the admin account
  and for anyone without a university account.
- **Value:** high for users, medium for administrators.
- **Note:** sign-in proves *who* someone is; it does not tell CES their role or
  courses. It works best together with 3.1.

### 3.3 Staff / HR records — *medium value*

- **What it gives CES:** lecturers, HODs, deans and their departments/faculties.
- **Fixes:** lecturer upload spreadsheets; out-of-date HOD/Dean assignments.
- **Needs from RMU:** staff ID, name, email, department, position, active status.
- **Effort:** low to medium (same pattern as 3.1).
- **Value:** medium — staff change far less often than students.

### 3.4 Timetable / course allocation — *medium value*

- **What it gives CES:** which lecturer teaches which course each semester.
- **Fixes:** HODs/secretaries assigning lecturers by hand every semester; reports
  crediting the wrong lecturer.
- **Needs from RMU:** course code, lecturer staff ID, year, semester. Often lives
  in the same system as 3.1.
- **Effort:** low once 3.1/3.3 exist.

### 3.5 Academic calendar — *low value*

- **What it gives CES:** semester start/end and evaluation-window dates.
- **Fixes:** two or three date entries per semester.
- **Effort:** low, but the manual step is small. **Recommend: not worth a
  connection**; keep typing the dates in.

### 3.6 Learning platform (e.g. Moodle) — *optional*

- **What it gives:** a "Evaluate this course" link or reminder inside each course
  page, where students already are.
- **Effort:** very low if it is just a link to CES (no data exchange). Anything
  deeper (embedding, grade-gating) is **not recommended**: tying evaluation to
  grades puts pressure on anonymity.

### 3.7 SMS reminders — *optional*

- **What it gives:** text-message reminders to students who have not finished.
- **Needs:** an SMS gateway account (cost per message) and student phone numbers,
  which CES does not hold today.
- **Recommend:** try email reminders first (CES can already send email); revisit
  SMS only if response rates stay low.

### 3.8 Quality / ISO records and management reporting — *already covered*

- The ISO process needs evaluation summaries filed with the QA records
  (and, from 3.6, the corrective-action forms).
- **Recommend: no connection.** The 3.4b Excel downloads and the corrective-action
  loop in 3.6 cover this. A data-warehouse feed can be added later using the same
  summary-only rule (2.1).

---

## 4. How a connection would work (for any of 3.1, 3.3, 3.4)

Three ways, from simplest to most involved. Each step up removes more manual work
but needs more from RMU IT.

| Option | How it works | Needs from RMU IT | Manual work left |
|---|---|---|---|
| **A. Standard file, uploaded** | IT exports a file in an agreed layout; a secretary/admin uploads it to CES each semester. CES matches by student/staff ID, adds new people, updates changed ones, deactivates leavers, shows a preview before saving. | An export in the agreed columns | One upload per semester |
| **B. Scheduled file drop** | IT's system drops the same file in an agreed folder (or SFTP) nightly; a CES scheduled job imports it and emails the admin a summary. | A scheduled export + a folder CES can read | None (check the summary) |
| **C. Direct read** | CES reads a read-only database view or API on a schedule. | A read-only account/API key and network access from the CES server | None |

**Recommendation:** build **A first**, designed so B and C reuse the same
matching-and-update code. A is useful immediately (it replaces the per-department
uploads with one university-wide file), needs only a spreadsheet from IT, and
proves the data and the matching rules before anything is automated.

---

## 5. Recommended order

| Step | What | Why this order |
|---|---|---|
| 1 | **Student records + registrations, Option A** (3.1) | Fixes the biggest accuracy problem; only needs an export from IT |
| 2 | **Lecturer allocation** in the same file format (3.4, 3.3) | Same matching code; removes per-semester lecturer assignment |
| 3 | **Single sign-on** (3.2) | Biggest convenience gain, once user records reliably match university IDs/emails |
| 4 | Move steps 1–2 to **Option B or C** | Only after the file layout has been stable for a semester |
| — | Learning-platform link, SMS, calendar, data warehouse | Optional; only if a specific need appears |

---

## 6. Decisions needed

| # | Question | Recommended answer | Who decides |
|---|---|---|---|
| D1 | Which system holds student records and course registrations, and can IT export it? | Name the system; ask IT for a semester export | Registry + IT |
| D2 | Should registrations replace the department + level rule for deciding who evaluates what? | Yes when a registration file exists; keep the old rule as fallback | QA / Academic Affairs |
| D3 | Which identity provider is behind `@rmu.edu.gh` accounts? | Name it; ask IT to register CES as an app | IT |
| D4 | Keep local passwords alongside single sign-on? | Yes, for admin and for users without a university account | IT + Admin |
| D5 | Who owns the import each semester (Option A)? | Registry or the CES admin, not each department secretary | Registry |
| D6 | When someone disappears from the export, deactivate them in CES? | Yes, deactivate (never delete — their past completions stay) | Admin |
| D7 | Any learning-platform link or SMS reminders? | Not now; revisit after one semester of email reminders | QA |
| D8 | Can CES's summaries be sent to any other system? | Only summary figures meeting the ≥5 rule; never individual answers | QA + Data Protection |

---

## 7. What happens next

Once D1–D3 are answered, the first build (Step 1) is roughly:

1. Agree the file layout with IT (columns, ID format, how semesters are named).
2. Add a `course_registrations` table and a university-wide import page with a
   preview ("23 new, 4 changed, 2 leaving") and an audit entry.
3. Teach the eligibility check to use registrations when present.
4. Check every report's "students expected" figure against the registration list.

Until then, CES keeps working exactly as it does today.
