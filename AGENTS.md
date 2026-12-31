# bookly travel Development Guidelines

Auto-generated from all feature plans. Last updated: 2026-08-22

## Active Technologies
- PHP 8.3+ (Laravel 11) backend; TypeScript 5+ (Next.js 16) frontend (feature/016-blog-travel-insights)
- PostgreSQL (JSONB-localized columns on `blog_posts` + `author_profiles`; `blog_post_tours` pivot for related tours; single `blog_category_id` FK on `blog_posts`; Redis for list/category/sitemap cache + queue) (feature/016-blog-travel-insights)

- PHP 8.3+ (Laravel 11), TypeScript 5+ (Next.js 16) + Laravel 11, Sanctum, Filament 3, Next.js 16, Tailwind CSS, next-intl (fix/014-notifications-vouchers-remediation)

## Project Structure

```text
backend/
frontend/
tests/
```

## Commands

npm test; npm run lint

## Code Style

PHP 8.3+ (Laravel 11), TypeScript 5+ (Next.js 16): Follow standard conventions

## Recent Changes
- feature/016-blog-travel-insights: Added PHP 8.3+ (Laravel 11) backend; TypeScript 5+ (Next.js 16) frontend

- fix/014-notifications-vouchers-remediation: Added PHP 8.3+ (Laravel 11), TypeScript 5+ (Next.js 16) + Laravel 11, Sanctum, Filament 3, Next.js 16, Tailwind CSS, next-intl

<!-- MANUAL ADDITIONS START -->
## Git Worktree & Branch Development Policy

- **Single canonical worktree:** Use **one canonical Git worktree only**: `/home/hatem/projects/bookly-travel`.
- **Canonical development location:** All future development, testing, and implementation phases must take place inside `/home/hatem/projects/bookly-travel`.
- **Feature branches only:** Use standard Git feature branches within `/home/hatem/projects/bookly-travel` instead of creating additional worktrees.
- **No extra worktrees without approval:** Do not create additional Git worktrees without explicit user approval.
- **Clean tree before switching:** Verify that the working tree is clean (`git status`) before switching branches.
- **Protect user changes:** Never overwrite, reset, clean, or discard existing user changes.
- **Preserve delivery workflows:** Preserve existing branch, PR, review, and CI acceptance workflows.
- **Approval gate for external/integration actions:** Do not push, merge, or deploy without explicit user approval.
- **Architecture & acceptance gates:** Maintain all existing Bookly Travel architecture, project constitution requirements, and active acceptance gates (including **Gate A = `NO-GO`** until explicitly cleared).

> **Effective Scope:** This permanent policy becomes repository-wide once `docs/canonical-worktree-policy` is approved and merged into `main`. Observe the single-worktree policy immediately for all local development and future Codex/agent sessions.
<!-- MANUAL ADDITIONS END -->


# Task Management & TODO Guidelines
- When viewing, querying, adding, updating, or deleting project tasks or TODOs, ALWAYS use the TODO MCP tools (`todo_get_tasks`, `todo_add_tasks`, `todo_update_tasks`, `todo_delete_tasks`, `todo_clear_category`, `todo_move_category`) on server `todo-mcp` or `todo-extension`.
- NEVER edit the `.todo` file directly with file modification tools.
