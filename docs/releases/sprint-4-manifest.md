# Sprint 4 Migration Manifest (`dev -> tst`)

- **Prepared At (Asia/Manila):** `2026-12-31T22:27:18+08:00`
- **Verified Stories (`In Review` / `UAT Test`):** 23

## Ordered Repositories

| # | Repo | Role | `dev` SHA | `tst` Health URL | DB Target | Stories |
|---|---|---|---|---|---|---|
| 1 | `Hdjrz1/employeeactscollegeseduph` | `db_owner` | `3ee0719` | https://tst.employee.actscolleges.edu.ph/api/health.php | `actscolleges_test` | SCRUM-667, SCRUM-555, SCRUM-556, SCRUM-179 |
| 2 | `Hdjrz1/libraryactscollegeseduph` | `db_owner` | `0886d1a` | https://tst.library.actscolleges.edu.ph/api/health.php | `actscolleges_library_test` | SCRUM-667, SCRUM-555, SCRUM-556 |
| 3 | `Hdjrz1/student-actscollegeseduph` | `non_db_owner` | `483a609` | https://tst.student.actscolleges.edu.ph/api/health.php | `-` | SCRUM-757, SCRUM-514 |
| 4 | `Hdjrz1/parent-actscollegeseduph` | `non_db_owner` | `a63560a` | https://tst.parent.actscolleges.edu.ph/api/health.php | `-` | SCRUM-757, SCRUM-514 |
| 5 | `Hdjrz1/admissionactscollegeseduph` | `non_db_owner` | `a936030` | https://tst.admission.actscolleges.edu.ph/api/health.php | `-` | SCRUM-757 |
| 6 | `Hdjrz1/actscollegeseduph` | `non_db_owner` | `f0c6d23` | https://tst.actscolleges.edu.ph/api/health.php | `-` | - |
| 7 | `Hdjrz1/careersactcollegeseduph` | `non_db_owner` | `7895be0` | https://tst.careers.actscolleges.edu.ph/api/health.php | `-` | SCRUM-757, SCRUM-764 |
| 8 | `Hdjrz1/actscolleges-rfid` | `conditional_edge` | `3386f67` | https://tst.rfid.actscolleges.edu.ph/health | `-` | SCRUM-668 |

## 3-Tier Blast Radius

- **Direct:** devsecops-templates, employee, library, rfid, student, parent, admission, careers
- **Adjacent:** public
- **Critical Path:**
  - SSOT DB migrations (employee: actscolleges_test, library: actscolleges_library_test)
  - Auth / Session / 3-Campus RBAC (Main, Annex A, Annex B)
  - Zero-leak /api/health.php probes & non-prod SMS/SMTP whitelists (SCRUM-516)
  - Gate-2 dev -> tst PR evidence verification

## `tst` Environment Safety Contract

- **Isolated DB Targets:** `actscolleges_test`, `actscolleges_library_test`
- **Canonical Campuses:** Main, Annex A, Annex B
- **QA Account Prefix:** `QA-` (admin, registrar, faculty, librarian, student, parent, applicant)
- **Messaging Whitelists (SCRUM-516):** Macrokiosk SMS = true, SMTP QA = true
- **Google Sandbox Targets:** Classroom/Forms/Meet = `qa_sandbox`
