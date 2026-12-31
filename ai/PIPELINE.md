# Pipeline Config

## Test Command

`php vendor/bin/phpunit`

Note: `composer install` currently needs Composer's security-advisory blocking disabled until the framework upgrade lands.

## CI Check Name

none

## Code Review Checks

- adversarial

## Base Branch

`cloud-move`

PRD work targets `cloud-move`, never `main`. `main` auto-deploys to the live site through Forge, so nothing may be committed, pushed or merged to it by the pipeline. Merging `cloud-move` into `main` is a maintainer-only step.

## Maintainer-Only Steps

Laravel Cloud actions (provisioning, environment variables, deployments, data import) and DNS changes are performed by the maintainer, never by the pipeline. Issues covering them are HITL.
