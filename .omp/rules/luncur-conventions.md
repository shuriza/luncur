---
description: House conventions for the Luncur Laravel + Inertia codebase. Read before adding controllers, services, requests, or policies.
---

# Luncur conventions

Derived from the existing codebase. Follow these; check a sibling file when unsure.

## Authorization

- Authorize in the controller with `Gate::authorize('<ability>', $project)` — the codebase does not use `$this->authorize()`.
- Abilities live on `App\Policies\ProjectPolicy`. Add a new ability there instead of an inline ownership check in a controller or query.
- Multi-tenancy is per project: every project-scoped query must be reached through an authorized `$project`, or through a service that already received one.

## Layering

- Business logic belongs in `App\Services\*` (e.g. `ProjectService`, `SiteDeploymentService`, `ProjectAccessService`), injected into controllers via constructor property promotion.
- Controllers stay thin: validate, authorize, call a service, return an Inertia response or redirect.
- Shared validation/safety traits live in `App\Concerns` (e.g. `ValidatesArchivePaths` for archive/path handling).

## Validation

- Use Form Requests in `App\Http\Requests` (`StoreProjectRequest`, `PublishReleaseRequest`, …) and read `$request->validated()`.

## Inertia responses

- Do not expose raw models. Whitelist props explicitly and include `can*` booleans computed with `Gate::allows(...)` (e.g. `canUpdate`, `canPublish`, `canManageMembers`) so the React page can gate UI.

## Frontend

- Route URLs come from Wayfinder-generated helpers, not hardcoded strings.

## Tests

- Class-based PHPUnit feature tests under `tests/Feature`. Add coverage for new controller/service behaviour; do not create throwaway scripts when a test proves the same thing.
