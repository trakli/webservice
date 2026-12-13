# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [2.0.0-beta.5] - 2026-12-13

Codename: Ailanthus, fifth beta.

### Added

- Server messages, emails and validation errors in the user's language
- Arabic and Russian
- Screenshot demo accounts in any app language

### Fixed

- Import replies, chat replies and the budget digest use the user's language when they run in the background
- Transfer descriptions and uncategorized spending in stats are translated

## [2.0.0-beta.4] - 2026-12-09

Codename: Ailanthus, fourth beta.

### Added

- An assistant for each import that answers questions about the statement and changes, skips or rematches rows, with undo
- Saved import rules that apply to later imports
- Sign in with a code sent by email
- Claude and ChatGPT can connect to an account over MCP with OAuth
- Two months of demo activity with budgets and debts

### Changed

- Model calls are metered through the agents package

### Fixed

- Statements no longer read words such as UBA or OUT as currencies
- Long statements are sent to the model in batches instead of timing out
- Rows from the model are linked to the owner's wallets, parties and categories
- An unreachable document reader is reported instead of an empty document
- The demo transfer is no longer dated in the future early in the month

## [2.0.0-beta.3] - 2026-11-22

### Added

- Shared workspaces for family and group budgets
- Transaction and check-in streaks with reminders
- Admin engagement metrics and feedback tools
- Paid access and monthly AI usage limits

### Changed

- Finance records support workspace ownership and sharing
- The application requires PHP 8.4 and runs on Laravel 12

### Fixed

- Category creation retries return the existing category
- Streaming assistant responses retain extended thinking and usage accounting

## [2.0.0-beta.2] - 2026-08-12

Codename: Ailanthus, second beta.

### Added

- Transactions and period statements download as CSV, XLSX or PDF; a transaction
  download carries the same filters as the listing, and a statement carries the
  same figures as the analytics screen
- The assistant reaches budgets, refunds, reminders, groups and transfers: it can
  say how a budget is doing and record money coming back as a refund rather than
  fresh income
- The assistant proposes a change across many transactions at once, confirmed as
  one sweep instead of a card per row
- Reminder columns that existed only in the conformance spec now have a migration
  behind them

### Changed

- The assistant answers in the user's own currency, converting at the same rates
  the rest of the app uses, and asks when the currency cannot be known
- Confirmation cards name the record being changed rather than its internal id
- A transaction takes a single category; one saved earlier keeps its first
  category and drops the rest when saved again
- Feature gating moved to the shared entitlements package; behaviour is unchanged,
  with every feature allowed and nothing metered
- An export larger than a format can render is refused up front, naming the limit
  that applied and what the other formats allow

### Fixed

- A database that falls behind its migrations answers with a clear error naming
  what is missing, instead of accepting writes it cannot complete
- Every table the assistant can read is scoped to the person asking, and transfer
  rows no longer inflate the income and spending it reports
- Boolean flags sent as text by form and multipart requests are accepted, so
  recurring transactions can be created from the mobile app
- Transfers keep their decimal precision, so cents no longer vanish and small
  conversion rates no longer produce zero amounts
- A second device can no longer overwrite the client id created by the first
- Imported rows without a usable amount fail with a reason instead of importing as
  zero, and transfer rows import as transfers again
- Deleted records report as changed, so clients apply the deletion
- A holding created with automatic pricing is priced at creation instead of
  reporting zero until the next repricing run

## [2.0.0-beta.1] - 2026-07-11

Codename: Ailanthus, first of the tree-name series.

### Added

- AI assistant that can act, not just answer: confirm-before-write actions, live
  turn progress streamed over websockets, and canvas reports it can render,
  update, and export
- Assistant turns attached documents such as bank statements into reviewable
  imports
- Admins can run system-wide AI chat queries
- Per-user agent token-usage metrics
- Model Context Protocol server: external AI clients (Claude Desktop, Cursor)
  read and act on a user's finance data with tokens the user issues, across
  wallet, transaction, category, party, and stats tools
- CAMT.053 bank-statement import plugin
- Statement fees recorded as linked charges on import
- Intent tagging, financial position, and asset holdings
- Exchange-rate and asset-price endpoints
- Entitlements seam for gating features, limits, and metered usage
- Integrations registry and listing endpoint, with integrations describing their
  own client UI
- Admin console with engagement metrics and outreach
- Admin status exposed in the user payload
- Delivery: hosted-image build, a per-commit image on merge and latest on
  release, staging deploys, and local docker queue processing

### Changed

- After you confirm an action, the assistant carries on with your original
  request and completes the step that needed the new record
- Smarter statement imports: statement fields are matched by reading the header
  rather than fixed positions, so values map to the right fields
- Bulk outreach sends are queued
- Country preference key renamed to `country`

### Fixed

- SmartQL AI queries are scoped to the requesting tenant
- Budgets track spend accurately across currencies, using the right conversion
  rate and direction and auto-converting transactions in another currency
- Holdings and stats return a consistent response envelope
- The API docs report the running app version
- Authenticated requests are rate-limited per user

### Performance

- Faster chat turns: two model round-trips dropped from each turn
- Faster stats: transaction relations come from already-loaded data, and
  sections load progressively

## [1.1.2] - 2026-05-18

### Fixed

- Brand logo in outgoing emails now renders consistently across desktop, web, and mobile mail clients; the previous inline SVG was being stripped or ignored

## [1.1.1] - 2026-05-03

### Added

- Negative-balance transactions when the user opts in via configuration; transfer responses surface "insufficient balance" as the explicit blocker when the guard fires
- Outgoing emails redesigned and localised to the recipient's language, with a dev preview endpoint
- Imports confirm step resolves targets by id and can auto-create missing entities
- Configurations API exposes the full list of allowed keys in OpenAPI; inactivity reminder keys can now be set through it

### Changed

- Transaction attachments now record their real type (`image`, `pdf`, or `document`) derived from the upload's MIME, and the file validators on both transaction endpoints accept the formats users actually attach (images, PDFs, common office formats, plain text and CSV) up to 5 MB
- Notification mark-as-read accepts `client_id` and `read_at` so mobile-driven sync stays consistent across devices

### Fixed

- Restored the service-level negative-balance guard on transfers
- Pinned the budget progress test clock so date-sensitive assertions stop flaking depending on when the suite runs

## [1.1.0] - 2026-04-19

### Added

- Budgets with polymorphic owner (user today, workspace/couple tomorrow) and polymorphic targets across categories, groups, and wallets; weekly / monthly / yearly / custom period types; opt-in rollover with a `budget_period_states` history and a manual `close-period` endpoint; threshold and forecast alerts surfaced through the existing Reminder pipeline
- Explicit refund tracking via a `Refund` model and `Refundable` trait — marked refunds reduce net spend on matching budgets
- Syncable refunds and budget period states with paginated sync endpoints so mobile clients can mirror the tables offline
- Schema conformance service with `schema:verify` / `schema:conform` commands (auto-applied on migrate) and a middleware that returns 503 on drift
- AI chat sessions with messages and async processing, a Prism-based classifier that routes questions to SmartQL with a language-model fallback, and AI-generated chat titles after the first reply
- Advanced document importer with pluggable processors and configurable auto-creation of entities during import
- Transaction index now supports filtering and returns totals alongside the list
- Transfers gained `show`, `destroy`, update and soft-delete endpoints; transactions are embedded in Transfer responses and responses include the transfer client-generated id
- Insights and inactivity emails are now sent by default

### Changed

- Polymorphic `Remindable` trait replaces the one-off `budget_id` column on reminders, so future subjects can opt in without another migration
- Stats extracted from the controller into a dedicated `StatsService`; transfer transactions are excluded from aggregation
- Transfer relations are eager-loaded with cascade deletes, and transfer-transaction serialization is optimized
- Dev Docker setup migrated to the `laravel-docker-dev` image; obsolete dev Docker build CI job removed
- SmartQL is wired for Gemini and now requires an LLM key; LLM defaults harmonized across AI services; chat plumbing simplified
- OpenAPI docs regenerated

### Fixed

- Chat authorization hardened and data extraction made null-safe; classifier and fallback prompts made more data-aware; assistant replies are now reliably paired with the correct user question
- Exchange rates greater than zero are accepted during transfers
- Transfer and transaction responses return a fresh `syncState` on write

## [1.0.2] - 2026-03-06

### Added

- Account deletion, admin endpoints, and CLI commands
- Locale-based translation for default categories and groups
- File access endpoint with link attribute on transactions
- Index and update endpoints for transfers
- Duplicate transaction prevention during transfer sync
- Code coverage checks and test database configuration
- Static analysis tooling (phpmd, phpstan, phpcs)

### Fixed

- Transactions and transfers now ordered by datetime desc, created_at desc
- Flaky test failures in StatsControllerTest by freezing time
- Integer ID handling via PDO options and wallet ID casting
- Multipart/form-data encoding for transaction file uploads
- Duplicate transfers prevented during mobile sync

### Changed

- Updated OpenAPI documentation
- Customized phpcs rules for less aggressive linting

## [1.0.1] - 2025-01-18

### Fixed

- Transactions API now returns newest transactions first (ordered by created_at)
- User model now allows mass assignment of email_verified_at field

## [1.0.0] - 2025-01-13

### Added

- REST API for transactions, wallets, categories, groups, and parties
- User authentication via Laravel Sanctum
- OAuth support for social login
- File attachments for transactions
- Transfer support between wallets
- Statistics and reporting endpoints
- CSV/JSON import functionality
- AI chat integration
- OpenAPI documentation
- Syncable trait for offline-first mobile support
