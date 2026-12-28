# Changelog

All notable changes to Work Tracker are documented here.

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
