# ERP Foundation

## Purpose

Define the testable base for an API-first modular ERP and its technical reference module.

## Requirements

### Requirement: Tenant bound access

The system SHALL authenticate users with short-lived opaque tokens. Each token SHALL bind to one tenant. Access SHALL require both a live membership and the action permission.

#### Scenario: Another tenant header is presented

- **WHEN** a caller presents a valid token with a header for a different tenant
- **THEN** the API refuses access without disclosing any tenant-owned record

### Requirement: Versioned JSON contract

The native API SHALL expose its version under /api/v1 and validate its documented success and error schemas. Every API response SHALL carry a server-generated request ID.

#### Scenario: Invalid request data is submitted

- **WHEN** an authorized caller submits an entry with an invalid status
- **THEN** the API responds with a validation error and a correlation ID without creating an entry

### Requirement: Atomic write and processing

The system SHALL persist the reference entry, audit record and outbox event in one transaction. The relay SHALL publish committed events to the configured queue. Workers SHALL idempotently process events within their tenant context.

#### Scenario: An event is delivered twice

- **WHEN** the worker receives the same committed event again
- **THEN** the persisted projection remains unchanged

### Requirement: Isolated verification

The system SHALL support a Docker development environment and an isolated MariaDB and Redis test environment using synthetic data.

#### Scenario: The foundation suite runs

- **WHEN** the Docker tests service runs
- **THEN** it checks access boundaries, migrations, runtime contracts and Redis processing without connecting to the reference backup
