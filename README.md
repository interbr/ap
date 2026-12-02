# hdfepp.io /dev

![PHP](https://img.shields.io/badge/PHP-8.4-777BB4?logo=php&logoColor=white)
![MariaDB](https://img.shields.io/badge/MariaDB-11.8-003545?logo=mariadb&logoColor=white)
![Etherpad](https://img.shields.io/badge/Etherpad-API%201.2.15-8D4004)
![License](https://img.shields.io/badge/license-view%20LICENSE.md-blue)

**Help Desk for Earth' Peoples Problems (except IT)** — a platform where people ask questions and other people answer them.

> 🌍 The working webpage is **[hdfepp.io](https://hdfepp.io)**.
> This branch holds the development copy — it is not the site and carries no user-facing function.

---

## How it works

1. A visitor writes a question, categorizes it and confirms their e-mail (double opt-in).
2. Up to **5 volunteer agents** — awake in their own timezone at that moment — receive the question by e-mail.
3. The agents **co-write the answer live in an Etherpad pad** (90-minute window).
4. The finished answer is e-mailed back to the asker; a cron job sends an apology if nobody answered in time.

## Stack

| Layer      | Technology                              |
|------------|-----------------------------------------|
| Backend    | PHP 8.4, plain procedural pages         |
| Database   | MariaDB (`hdfepp` live / `hdfepp_test` dev) |
| Co-writing | Etherpad Lite via API 1.2.15            |
| Mail       | PHPMailer over sendmail                 |

## This branch: `dev/php8-copy`

- **PHP 8.4 modernization** of the question / answer / agent flows (typed signatures, prepared statements).
- **`tools/make-subdir-copy.sh dev`** — regenerates the internal test copy under `html/dev/`:
  depth-aware URL rewriting, `__ROOT__` collapse, includes pointed at `php-dev/`.
- **`ap/php-dev/`** — test libraries + test `configuration.php` (outside the webroot, git-ignored).
- **Test database** — `hdfepp_test`, seeded from `content/sql-hdfepp-test.sql` (git-ignored).

```bash
./tools/make-subdir-copy.sh dev   # regenerate the copy after code changes
```

No credentials, personal data or generated artifacts are tracked in git.

---

Project page: <https://hdfepp.interlectual.org> · Contact: see the imprint on hdfepp.io
