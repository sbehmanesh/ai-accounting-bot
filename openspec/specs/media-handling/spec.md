## Purpose

Normalizes audio and image payloads coming from Telegram and Bale into one platform-neutral media record with validation and temporary storage, so the AI pipeline and business logic consume media uniformly and never hold large media permanently.

## ADDED Requirements

### Requirement: Common media representation
The system SHALL represent every downloaded audio or image as a common Media record carrying at least `user_id`, `platform`, `type` (audio or image), `mime_type`, `size`, `duration` (when applicable), `external_file_id`, `storage_path`, and a metadata store. Telegram and Bale media SHALL be normalized into this same shape.

#### Scenario: Image from Telegram and Bale converge
- **WHEN** a photo arrives from Telegram and a photo arrives from Bale
- **THEN** both are stored as Media records with `type=image` and their respective `platform` and `external_file_id`, with no platform-specific fields leaking into the rest of the system

### Requirement: MIME and size validation
The system SHALL validate media MIME type and size against configured limits before processing, and SHALL reject unsupported or oversized media with a friendly Persian message.

#### Scenario: Oversized voice
- **WHEN** an audio file exceeds the configured size limit
- **THEN** the system rejects it, logs the rejection, and tells the user in Persian that the file is too large

#### Scenario: Unsupported MIME
- **WHEN** a media item has an unsupported MIME type
- **THEN** the system rejects it and informs the user in Persian that the format is not supported

### Requirement: No permanent large media storage
The system SHALL NOT permanently store large media files by default. It SHALL use temporary storage and SHALL retain the `external_file_id` so the media can be re-fetched from the platform when needed for the current interaction.

#### Scenario: Media retained only for processing
- **WHEN** an audio message is processed and the AI request completes
- **THEN** the system keeps the Media metadata record but removes the local temporary file according to a configured retention policy

### Requirement: Safe media handling
The system SHALL treat downloaded media as untrusted, SHALL enforce file-size and MIME checks, and SHALL guard against malicious uploads (e.g. reject disguised MIME, cap dimensions/duration) before forwarding media to the AI provider.

#### Scenario: Disguised MIME
- **WHEN** a file's declared MIME does not match its actual content
- **THEN** the system rejects it and does not forward it to the AI provider

### Requirement: Media associated with user
The system SHALL associate every Media record with the internal user who originated it, so subsequent AI context and auditing can scope media to its owner.

#### Scenario: Media ownership recorded
- **WHEN** media is downloaded for an inbound update
- **THEN** the Media record is linked to the internal user resolved from that update
