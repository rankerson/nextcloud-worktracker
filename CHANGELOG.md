# Changelog

All notable changes to Work Tracker are documented here.

## 1.0.18 - 2026-12-28

- Move personal project administration to native personal settings and global project administration to native administrative settings.
- Add administrator-managed global projects and explicit archive state without changing the scope or IDs of existing personal projects.
- Expose share management to project owners; preserve historical corrections when a share is revoked.
- Use minute precision in booking display, collision validation and duration calculation; preserve historical raw timestamps.
- Reject invalid ranges, restrict export size, escape XML-disallowed characters, remove sensitive error details and prevent caching downloads.
- Replace obsolete controller annotations with supported Nextcloud PHP attributes so non-admin users can access the app.
- Correct the background-job constructor for Nextcloud 35 and avoid duplicate rows in lists of shared projects.
- Validate Store metadata against the published schema and expand static, dependency, API and browser checks.
- Improve the optional Docker installer's dry-run, version verification and backup handling.

## [1.0.17] - 2026-12-28

### Security
- Serialize per-user time-tracking mutations using Nextcloud's locking provider.
- Make time-entry changes and daily-summary rebuilds transactional.
- Validate full interval overlaps across local midnight and prevent pause/project-time overlap.
- Validate project-share recipients before replacing shares and make project/share changes atomic.
- Neutralize formula-like values in CSV exports.
- Clean up temporary XLSX files on both success and failure.

### Fixed
- Normalize interval endpoints before validating positive duration.
- Rebuild every affected day when deleting an open interval.
- Apply the user's timezone when archiving a project.
- Bound manual interval and export/recalculation ranges.
- Add regression coverage for CSV formula injection, open interval durations and daylight-saving transitions.
- Improve light/dark theme contrast and keyboard focus visibility.

### Compatibility
- No database schema changes. Existing data, IDs, indexes and historical project references are preserved.
