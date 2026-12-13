# Changelog


All notable changes to `nvl/taxonomy` are documented here.

## [Unreleased]

## [8.2.0] - 2026-12-13

<!-- NVL GENERATED CHANGES START -->
### Changed

- align nvl/activity and all remaining packages with PostgreSQL morph safety, --json doctors, and extendable factories
<!-- NVL GENERATED CHANGES END -->

## [8.1.0] - 2026-12-13

<!-- NVL GENERATED CHANGES START -->
### Changed

- add suite-wide PostgreSQL morph safety, batch APIs, caching, and orphan/retention lifecycle
<!-- NVL GENERATED CHANGES END -->

## [8.0.1] - 2026-12-10

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden all 26 packages, sync v8 docs and Boost skills for production
<!-- NVL GENERATED CHANGES END -->

## [8.0.0] - 2026-12-09

### Breaking Changes

- Advance to NVL Light family 8.0.0 and remove multi-tenant `nvl/ownership` isolation, adoption adapters, and `HasOwnership` model coupling.

## [7.5.1] - 2026-12-07

### Fixed

- Free-text slugs no longer depend on the request content locale. With `slugs.locale` null they transliterate with the installation's default content locale, so `Größe` resolves to the same term from every request locale instead of creating `groesse` under `de` and a duplicate `grosse` under `en` (or failing in a closed vocabulary). Existing slugs still resolve when referenced by slug or UUID; installations whose free-text references relied on a non-default request locale can pin it with `slugs.locale`.
- A vocabulary's `sort` (`position`, `slug` or `created_at`) now orders `TaxonomyReader::tree()`, `TaxonomyTree` and `$term->children` alike, and is read from the registered `TaxonomyDefinition`, so code-registered vocabularies honor it too.
- `TaxonomyReader::forOwners` reads owner/vocabulary sets up to `limits.bulk_terms` (500 by default), the limit writes already accept, instead of failing above 100 terms.
- Deleting a term with `DeleteTermStrategy::Reparent` to its own parent, or merging a term into its parent, no longer throws `DuplicateSiblingSlugException` when a child shares the removed term's slug.

<!-- NVL GENERATED CHANGES START -->
### Changed

- Waves 1-3 correctness, security, curl reuse, and skill fixes across 15 packages
<!-- NVL GENERATED CHANGES END -->

## [7.5.0] - 2026-11-17

### Fixed

- The membership proposal reviewed for a term merge now lists an owner's terms in the order they are stored and read back (position, then term id), so tied positions no longer show the destination before terms it is read after.
- `TaxonomyTerms::validateMerge()` (the `nvl:taxonomy:merge --dry-run` preview) runs every check the merge runs before writing, including the owner-scope guard and the membership policy review of each attached owner, so a preview no longer reports success for a merge the write rejects.
- Term identities that are not UUIDs are reported as not found instead of failing in PostgreSQL with SQLSTATE 22P02: `update()`, `delete()` and a reparenting destination throw `ModelNotFoundException`, a `move()` or `create()` parent throws `InvalidParentException`, and `merge()`/`validateMerge()` throw `TermNotFoundException`.
- Term positions above 2147483647 are rejected by `create()`, `update()` and `move()` with `InvalidArgumentException` instead of failing in PostgreSQL with SQLSTATE 22003. `Term::MAXIMUM_POSITION` names the bound.
- A sync or reconciliation that its write would refuse now fails before the membership policy is consulted, so a Shadow decision is never recorded for a set that Apply would refuse: more than one distinct term in an exclusive taxonomy (`InvalidTermOperationException`), an unknown name in a closed taxonomy (`ClosedVocabularyException`) or an unknown term identifier (`InvalidArgumentException`). Unknown names count once by the slug they would become, and repeated references to one term count once.

<!-- NVL GENERATED CHANGES START -->
### Changed

- consumer-audit fixes across the suite, UTC timestamps, core/forms release ordering
<!-- NVL GENERATED CHANGES END -->

## [7.4.0] - 2026-11-17

### Changed

- Require `nvl/core` 7.3.0, whose `TestServiceHosts` the package test fixtures use for disposable database and Redis hosts.

<!-- NVL GENERATED CHANGES START -->
### Changed

- native-only fixtures, storage-aware PostgreSQL filters, core 7.3 floors
<!-- NVL GENERATED CHANGES END -->

## [7.3.0] - 2026-11-17

### Fixed

- Term delete and merge, and member reorder, pass the freshly resolved canonical actor to the membership policy instead of the caller's instance.
- The merge proposal shown to the membership policy now matches the committed order: an owner already attached to the destination keeps the destination in place and drops the source; otherwise the source is replaced in place.
- Attach, detach, delete, merge and reorder proposals list each owner's current terms in the owner batch read order (position, then term id), so tied positions no longer make the proposal order nondeterministic.
- Manual assignment proposals deduplicate unknown references by the slug they will become, so the policy sees each new term once.
- Route binding through `Category`, `Tag` or another specialized subclass returns that class and stays inside its vocabulary.
- Merges keep attachments of soft-deleted owners instead of rejecting them, while still checking the owner's scope.

### Changed

- The README documents how to map localized category fields beyond name and description to a host-owned companion table.
- PostgreSQL tests now prove the sibling-slug unique index path and real lock contention in the delete and sync race.

<!-- NVL GENERATED CHANGES START -->
### Changed

- implement the Final spec audit for one release
<!-- NVL GENERATED CHANGES END -->

## [7.2.0] - 2026-11-16

### Added

- `TaxonomyMembershipOperation` enum and the `operation` field on `TaxonomyMembershipProposal`.
- `MembershipMatch` model and the `nvl_taxonomy_membership_matches` table (`tables.membership_matches`) storing the latest proposal per owner, taxonomy and source.
- A membership guard that reviews attach, detach, sync, reconcile, merge, delete and reorder with the bound `TaxonomyMembershipPolicy`.

### Changed

- A bound `TaxonomyMembershipPolicy` now also reviews manual and structural writes (source `manual`) and must return `Apply`; while one is bound, `HasTaxonomies` relationship helpers refuse writes.
- Sync clears the provider source on every row; attach clears it on the incoming terms.

### Fixed

- Membership authority is enforced on every write path; shadow proposals are stored.

<!-- NVL GENERATED CHANGES START -->
### Changed

- adoption flow, PostgreSQL proof, release health and 7.2 floors
<!-- NVL GENERATED CHANGES END -->

## [7.1.0] - 2026-11-16

### Highlights

- Order term memberships, reconcile them through declared policies, and retain membership order through term merges.

<!-- NVL GENERATED CHANGES START -->
### Changed

- close NVL consumer adoption and portability gaps
- Merge pull request #21 from nicolasvlachos/codex/consumer-postgresql-validation
<!-- NVL GENERATED CHANGES END -->

## [7.0.3] - 2026-11-13

### Fixed

- Normalize table prefixes in `TaxonomyDoctor` foreign-key diagnostics and wrap concurrent term mutations safely on PostgreSQL and SQLite.

<!-- NVL GENERATED CHANGES START -->
### Changed

- harden package runtime safety, PostgreSQL portability and test performance
<!-- NVL GENERATED CHANGES END -->

## [7.0.2] - 2026-11-11

### Fixed

- Force-deleting an already soft-deleted taxonomised model now removes its attachments instead of failing with "The canonical taxonomy owner is unavailable."; ownership boundaries still apply to the trashed owner.
- Reuse an open-vocabulary term that a concurrent request created during a sync instead of failing the sync with `DuplicateSiblingSlugException`, and report a term slug race lost at the unique index as `DuplicateSiblingSlugException` rather than a raw database exception.
- `Term::displayName()` and `displayDescription()` without a locale now answer from the tree's preloaded copy for the current locale.
- Batched owner reads (`TaxonomyReader::forOwners`) and host taxonomy filters add a plain equality beside each byte-exact text predicate, so queries use the attachment and term indexes instead of scanning the attachments table. Results are unchanged.

### Changed

- `Term::descendants()`, `Category::tree()` and `TaxonomyTree` now share one tree walk (`TaxonomyTree::nest()` / `TaxonomyTree::preorder()`); results and ordering are unchanged. The internal `TaxonomyConfiguration::table()` no longer takes an ignored default argument and the internal alias `TaxonomyOwnership::active()` is removed in favour of `declared()`.

<!-- NVL GENERATED CHANGES START -->
### Changed

- correct batched owner reads and concurrent tag creation
<!-- NVL GENERATED CHANGES END -->

## [7.0.1] - 2026-11-09

### Changed

- Refresh the inherited Ownership deletion API reference for ordinary models and native pivots.

<!-- NVL GENERATED CHANGES START -->
### Changed

- refresh inherited ownership deletion contracts
<!-- NVL GENERATED CHANGES END -->

## [7.0.0] - 2026-11-03

- Adopt the reviewed NVL 7 family for PHP 8.4+ and Laravel 13, with compatible required and optional NVL peers. Review the package upgrade guide before deployment.

### Changed

- Align NVL peers and consumer contracts on the coordinated 7.x line. Review [UPGRADING.md](UPGRADING.md) for adoption and application-owned integration requirements.

## [6.1.0] - 2026-10-23

<!-- NVL GENERATED CHANGES START -->
### Changed

- expose safe host APIs and harden package boundaries
<!-- NVL GENERATED CHANGES END -->

## [6.0.1] - 2026-10-21

### Changed

- Share configured Term registration, queue capture and native backfill mechanics while retaining tree, locale and canonical-parent isolation.
- Require optional Ownership >=6.0.1 when installed so new shared backfill callers cannot resolve an older runtime. Require Core >=6.0.1 for the shared model, queue or compatibility implementation.

## [6.0.0] - 2026-10-20

### Changed

- Resolve configured vocabulary and term subclasses with native ownership and canonical parent/attachment checks. Preserve tree, translation, association and maintenance isolation through reviewed adoption.
- Align required/development NVL peers on `^6.0`, optional peer conflicts on major 6, and `dev-main` on `6.x-dev`. Review [UPGRADING.md](UPGRADING.md) before rollout.

## [5.0.1] - 2026-10-08

### Changed

- Correct published-family verification and adoption guidance for local Dagger CI; runtime contracts are unchanged.


## [5.0.0] - 2026-10-08

### Added

- Added focused injectable contracts for all 9 selected public workflows, with native signatures and conditional defaults preserving host bindings. Added transient `TaxonomyTreeContract` and `TermResolverContract` for their native service APIs.

- Add bounded authorized many-owner Taxonomy DTO reads with explicit object maps, localized display copy, native morph identity, and independently bound SQL policies.
- Probe visible owner/vocabulary overflow at 101 attachments before loading terms or translations; successful lists contain at most 100 terms per requested group.

### Changed

- Classify the supported consumer PHP surface with explicit source annotations and restrict package model handles to declared identity and in-memory read fields; preserve existing workflow behavior and concrete signatures.
- Audit any/all/without/category host scopes for canonical storage, caller OR grouping, live owner and tenant guards, registered term visibility, and bounded category traversal; preserve optional compatible policy and reference semantics.
- Reject ambiguous host-filter correlation before SQL when owner storage shares the actual registered term or attachment table; preserve exact paired batch reads and empty term-filter semantics.

- Isolate owned cache and lock keys under `nvl:taxonomy:`; preserve generic host entries and explicit store choices.

- Adopt lockstep major 5 with required and development NVL peer floors of `^5.0`.
- Store native Laravel owner identity and preserve host morph maps and polymorphic queries.
- Review [UPGRADING.md](UPGRADING.md) before adopting the new names and infrastructure boundaries.

## [2.2.1] - 2026-09-26

### Documentation

- Clarify public support, contribution, and private security reporting paths.

## [2.2.0] - 2026-09-25

### Changed

- Prepare `nvl/taxonomy` for independent Composer and Git publication; require `nvl/core` for shared Support and Data services.

## [2.0.1] - 2026-09-22

- Documented immutable adoption mapping recovery, backup requirements, and
  bounded tenant-graph cleanup for tenant-local taxonomy cutovers.

### Added

- Added opt-in tenant-local term trees, translations, and owner attachments with
  reviewed expand/backfill/constrain adoption and split-tree copy ledgers.
- Added canonical owner and term guards across Actions, traits, maintenance
  commands, hierarchy operations, loaded relations, and raw attachment writes.

### Changed

- Scoped locale-aware slug generation to request/job lifecycles and keyed
  attachment, prune, and rebuild locks by the active tenant boundary.

## [2.0.0] - 2026-08-29

### Changed

- Established Taxonomy Actions, tree/resolver services, and owner traits as the
  2.0 consumer boundary; direct consumer Term queries and relation aggregates
  now fail Suite audit.

## [1.0.7] - 2026-08-22

### Changed

- Aligned the documented runtime requirement with the PHP 8.4+ package
  baseline.

## [1.0.5] - 2026-08-12

### Changed

- Released unchanged under the suite's shared version.

## [1.0.2] - 2026-08-12

- Added consumer contract coverage for owner queries, maintenance commands, registry validation, schema diagnostics, and distribution hygiene.
- Consolidated hierarchy uniqueness and optimistic-concurrency columns into the clean-install term migration.
- Standardized the localized-term table and configuration key as `terms_i18n`.
- Replaced unrestricted attachment-row mass assignment with an explicit field allowlist.
- Added stable owner morph aliases and UUID-backed attachment pivots.
- Made every mutation transaction use the configured storage connection with deadlock retries.
- Added typed delete strategies and change operations, mandatory optimistic revisions, subtree-aware depth checks, and ambiguity failures for hierarchical slugs.
- Enforced exclusive vocabularies, metadata depth, canonical slugs, and pre-resolution bulk limits.
- Isolated tree rebuilds by vocabulary, protected closed vocabularies from default pruning, and expanded doctor diagnostics.
- Hardened open-term races with savepoint-scoped unique recovery and locked stale-reference checks.
- Consolidated multi-term hierarchy validation into one locked snapshot and isolated merge dry-run validation.
- Required exact concrete owner aliases, rechecked owner existence around writes, and made owner cleanup idempotent before and after deletion.
- Reserved UUID-shaped slugs, bounded translated descriptions, and made doctor and prune maintenance paths resilient to malformed or changing state.

## [1.0.0] - 2026-08-08

- Added registered vocabularies and owners, UUID terms, nullable hierarchy, and typed metadata.
- Added dedicated translated name and description rows with deterministic fallback.
- Added create, update, move, attach, detach, sync, merge, prune, and delete Actions.
- Added cycle, depth, uniqueness, deletion, concurrency, and query-count protections.
