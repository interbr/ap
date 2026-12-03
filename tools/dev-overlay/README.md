# dev-overlay

Files in this directory are copied over `html/<SUBDIR>/` by
`tools/make-subdir-copy.sh` after the plain mirror of `html/`, so the
test copy (e.g. https://hdfepp.io/dev) can preview features that are
NOT yet in production `html/`.

Structure mirrors `html/`: `tools/dev-overlay/signup/index.php` lands
in `html/dev/signup/index.php`, and receives the same rewrites
(__ROOT__ collapse, include rewrite, depth-aware URLs) as every other
copied file.

Currently overlaid (source: branch `wip/week-stripe`):
- js/weekstripe.js              -- the 7-day stripe script (shared, single source)
- signup/index.php              -- stripe timetable, no history UI
- css/styles.css                -- stripe styles
- signup/agentSignupToDatabase.php -- weekly JSON + saved-dataset seed
- agentstatus/settings.php     -- stripe + Previous settings from saved entries
- agentstatus/agentChangeToDatabase.php -- weekly save + dataset build + seed
