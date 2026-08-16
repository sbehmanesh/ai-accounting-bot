## Purpose

Gives every real person a single, platform-independent internal identity, so the same human is one user whether they reach the app through Telegram or Bale — never identified solely by a platform-specific ID.

## ADDED Requirements

### Requirement: Platform-independent internal user identity
The system SHALL identify every real person by an internal user identifier that is independent of Telegram and Bale. Platform-specific identifiers SHALL be stored as attributes of a messaging account linked to an internal user, never as the primary user identity.

#### Scenario: New user from Telegram
- **WHEN** an update arrives from Telegram for an external user not yet known to the system
- **THEN** the system creates one internal user and one messaging account linked to it with `platform=telegram`
- **AND** the internal user identifier is the only identifier used by downstream business logic

#### Scenario: Same internal user across platforms
- **WHEN** a person who already has a Telegram messaging account later connects via Bale
- **THEN** the system attaches a Bale messaging account to the same internal user rather than creating a second internal user

### Requirement: Messaging account uniqueness per platform
The system SHALL enforce that a given external user identifier is unique within a single platform. The same external identifier MAY exist on a different platform under a different internal user.

#### Scenario: Duplicate Telegram account
- **WHEN** two internal users attempt to link the same Telegram external user identifier
- **THEN** the system rejects the duplicate so an external identity maps to exactly one internal user per platform

### Requirement: Resolve incoming update to one internal user
The system SHALL resolve every incoming webhook update to exactly one internal user by looking up the messaging account by platform and external user identifier, creating the internal user and messaging account on first contact.

#### Scenario: Returning user
- **WHEN** an update arrives for a platform + external user identifier that already has a messaging account
- **THEN** the system resolves it to the existing internal user without creating duplicates

#### Scenario: Unknown media-only or sparse update
- **WHEN** an update arrives without a resolvable external user identifier
- **THEN** the system logs the unresolvable update and does not process it as belonging to any internal user

### Requirement: Messaging account metadata
Each messaging account SHALL record `platform`, `external_user_id`, `username`, `display_name`, and a metadata store, and SHALL be updatable as the platform reports changes (e.g. changed display name).

#### Scenario: Display name change on platform
- **WHEN** a returning user's platform-reported display name differs from the stored value
- **THEN** the system updates the stored display name on the messaging account without affecting the internal user identity

### Requirement: Connecting platform identities
The system SHALL provide a mechanism for a user to link a second platform identity to their existing internal user, and SHALL prevent linking a platform identity that already belongs to another internal user.

#### Scenario: Link a free Bale identity
- **WHEN** a user links a Bale external user identifier that is not already linked
- **THEN** the system attaches the Bale messaging account to the user's internal user

#### Scenario: Link an already-owned identity
- **WHEN** a user attempts to link a Bale external user identifier already linked to a different internal user
- **THEN** the system refuses the link and informs the user the identity is already connected to another account
