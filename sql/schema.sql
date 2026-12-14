CREATE TABLE IF NOT EXISTS enrolments (
    id BIGSERIAL PRIMARY KEY,
    email TEXT NOT NULL CHECK (email <> '' AND email = lower(btrim(email))),
    first_name TEXT NOT NULL CHECK (btrim(first_name) <> ''),
    last_name TEXT NOT NULL CHECK (btrim(last_name) <> ''),
    course_code TEXT NOT NULL CHECK (course_code <> '' AND course_code = upper(btrim(course_code))),
    role TEXT NOT NULL CHECK (role IN ('student', 'teacher', 'assistant')),
    starts_at TIMESTAMPTZ NOT NULL,
    ends_at TIMESTAMPTZ NOT NULL,
    status TEXT NOT NULL CHECK (status IN ('active', 'suspended')),
    source_updated_at TIMESTAMPTZ NOT NULL,
    created_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW(),
    CONSTRAINT uq_enrolments_email_course UNIQUE (email, course_code),
    CONSTRAINT chk_enrolments_date_order CHECK (ends_at >= starts_at)
);

CREATE TABLE IF NOT EXISTS sync_state (
    id SMALLINT PRIMARY KEY CHECK (id = 1),
    revision BIGINT NOT NULL DEFAULT 0 CHECK (revision >= 0),
    updated_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);

INSERT INTO sync_state (id, revision) VALUES (1, 0) ON CONFLICT (id) DO NOTHING;

CREATE TABLE IF NOT EXISTS import_runs (
    preview_id UUID PRIMARY KEY,
    file_sha256 CHAR(64) NOT NULL CHECK (file_sha256 ~ '^[0-9a-f]{64}$'),
    status TEXT NOT NULL CHECK (status IN ('applied', 'failed')),
    summary_json JSONB NOT NULL,
    applied_at TIMESTAMPTZ NOT NULL DEFAULT NOW()
);
