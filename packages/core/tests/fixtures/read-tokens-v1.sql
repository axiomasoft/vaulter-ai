-- Legacy four-kind read token DDL, pinned before the sheet_range migration.
-- The PostgreSQL constraint name is deliberately quoted to exercise catalog-based lookup.
-- pgsql
CREATE TABLE {{table}} (
    token_hash bytea PRIMARY KEY CHECK (octet_length(token_hash) = 32),
    tenant_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(tenant_id) BETWEEN 1 AND 255),
    project_scope varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(project_scope) BETWEEN 1 AND 255),
    effective_subject varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(effective_subject) BETWEEN 1 AND 255),
    resource_id varchar(255) COLLATE "C" NOT NULL CHECK (octet_length(resource_id) BETWEEN 1 AND 255),
    selector_kind varchar(16) NOT NULL CONSTRAINT "Legacy.Kind""Check" CHECK (selector_kind IN ('text_outline','text_block','sheet_catalog','sheet_table')),
    source_generation bigint NOT NULL CHECK (source_generation BETWEEN 0 AND 9007199254740991),
    source_position bigint NOT NULL CHECK (source_position BETWEEN 0 AND 9007199254740991),
    schema_revision varchar(128) NOT NULL CHECK (schema_revision <> ''),
    complete_scope boolean NOT NULL,
    issued_at timestamptz NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at timestamptz NOT NULL CHECK (expires_at > issued_at),
    key_id varchar(128) NOT NULL CHECK (key_id <> ''),
    encrypted_selector_dependencies bytea NOT NULL CHECK (octet_length(encrypted_selector_dependencies) > 0)
);
CREATE INDEX {{expiry_index}} ON {{table}} (expires_at);

-- sqlite
CREATE TABLE {{table}} (
    token_hash blob PRIMARY KEY CHECK (length(CAST(token_hash AS BLOB)) = 32),
    tenant_id text NOT NULL CHECK (length(CAST(tenant_id AS BLOB)) BETWEEN 1 AND 255),
    project_scope text NOT NULL CHECK (length(CAST(project_scope AS BLOB)) BETWEEN 1 AND 255),
    effective_subject text NOT NULL CHECK (length(CAST(effective_subject AS BLOB)) BETWEEN 1 AND 255),
    resource_id text NOT NULL CHECK (length(CAST(resource_id AS BLOB)) BETWEEN 1 AND 255),
    selector_kind text NOT NULL CHECK (selector_kind IN ('text_outline','text_block','sheet_catalog','sheet_table')),
    source_generation integer NOT NULL CHECK (source_generation BETWEEN 0 AND 9007199254740991),
    source_position integer NOT NULL CHECK (source_position BETWEEN 0 AND 9007199254740991),
    schema_revision text NOT NULL CHECK (schema_revision <> ''),
    complete_scope integer NOT NULL,
    issued_at text NOT NULL DEFAULT CURRENT_TIMESTAMP,
    expires_at text NOT NULL CHECK (expires_at > issued_at),
    key_id text NOT NULL CHECK (key_id <> ''),
    encrypted_selector_dependencies blob NOT NULL CHECK (length(CAST(encrypted_selector_dependencies AS BLOB)) > 0)
);
CREATE INDEX {{expiry_index}} ON {{table}} (expires_at);
