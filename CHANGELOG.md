# Changelog

All notable changes to `forms-for-laravel` are documented in this file. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and the project uses
[Semantic Versioning](https://semver.org/).

## Unreleased

## 2.0.1 - 2026-12-16

### Fixed

- A blank stored value in a `date` or `datetime` field reads back as stored instead of as the current time.
- Resuming a draft or joining a submission whose whole submission is soft-deleted throws
  `DraftNotFoundException` / `SubmissionNotFoundException` instead of a unique constraint violation.
- Two concurrent resumes of the same draft no longer both store their answers: the draft is locked
  while it is resumed, so each field keeps one row.
- Force-deleting a form, group or field purges its submissions' uploads (files and media rows)
  instead of leaving them behind after the database cascade.
- A field that stores a plain value is validated on that value even when the request also carries
  an upload at the same path.
- The `reviews_disabled` message names the setting through a `:setting` placeholder (en, sk); the
  text is unchanged.

## 2.0.0 - 2026-11-07

### Changed

- **Breaking:** requires Laravel 13; Laravel 12 is no longer supported. Upgrade the application to Laravel 13 before updating.
- Requires the 2.x releases of the Roundly packages it builds on (their Laravel 13 releases).
- Maintenance: tested on PHP 8.4, 8.5 and 8.6; the test suite runs on Pest 5.

## 1.0.4 - 2026-10-17

### Fixed

- Factories build the configured model when a host swaps it.

## 1.0.3 - 2026-10-11

### Changed

- Documentation: the README hero image uses an absolute URL, so it renders on Packagist and other
  sites.
- Maintenance: requires the latest roundly packages — package-toolkit `^1.3.0`, enums `^1.1.0`, approvals `^1.2.3`, attributes `^1.1.0`, media-library `^1.1.2`; dev: testing `^1.2.1`.

## 1.0.2 - 2026-10-04

### Fixed

- A field that fails its type check now names the expected type in words, in the current locale
  ("must be a valid list" / "must be a valid date" instead of "a valid array" / "a valid datetime");
  the names are translatable under `forms::messages.types.*` (English and Slovak).
- `DraftNotFoundException` and `SubmissionNotFoundException` messages now write "UUID" in capitals.

## 1.0.1 - 2026-10-04

### Changed

- Maintenance: `composer.json` `homepage` and `support.docs` now point to the documentation site.

### Fixed

- Slovak (`sk`) translations now ship alongside English for every language file.

## 1.0.0 - 2026-10-03

Initial public release.

### Added

- Multi-step forms stored in your database — forms, groups and fields as swappable Eloquent
  models — with per-field validation rules and stored submissions.
- A fluent builder, `Forms::define('contact', 'Contact us')->group(...)->create()`, with typed
  field shortcuts (`email()`, `number()`, `date()`, `select()`, `file()`, …) and custom messages.
- Conditional fields with `requiredWhen()` and `visibleWhen()`, enforced during validation.
- A `Forms` facade over an injectable `FormsManager` to `find()`, `validate()` and `submit()`,
  rejecting closed (non-public or expired) forms unless you pass `bypassClosed: true`.
- Draft submissions that save now and `finalize()` later, and a submissions reader that returns
  one keyed answer set per submission, filterable by sender, uuid (`whereUuid()`) and review
  outcome (`pendingApproval()`, `approved()`, `rejected()`).
- `Forms::submission($uuid)` to read one submission or draft (`get()`, `model()`), finalize it or
  open its review; an unknown uuid throws `SubmissionNotFoundException`.
- `Forms::update()` to change a form's structure in place, and declarative forms from config
  synced with `forms:sync`.
- Typed field values — numbers, booleans, dates and arrays read back as real PHP types — through
  attributes-for-laravel.
- File and image fields stored as media on the submission, served only through signed URLs when
  private, through media-library-for-laravel.
- Optional multi-approver review of whole submissions (`Forms::review($submission)` or by uuid)
  through approvals-for-laravel, mirrored back onto the submission status.
- A `HasForms` trait (`submitTo()`, `draftTo()`), custom field resolvers, autofill classes, query
  scopes and API resources (`FormResource`).
- Events for submissions and for every form, group and field change, and `Forms::fake()` — a
  recording `FormsManager` subtype that still performs — with assertions such as
  `assertSubmitted()`, `assertReviewOpened()` and an `assertNothing*` / `assertNo*` counterpart for
  each, covering calls through builders, `Forms::submission()`, `HasForms` and `forms:sync`.
