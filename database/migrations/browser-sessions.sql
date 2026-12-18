CREATE TABLE auth_browser_sessions (
    id CHAR(32) PRIMARY KEY,
    session_digest CHAR(64) NOT NULL UNIQUE,
    user_id BIGINT NOT NULL,
    token_version INTEGER NOT NULL,
    user_agent VARCHAR(200) NOT NULL,
    last_seen_at BIGINT NOT NULL,
    expires_at BIGINT NOT NULL
);

CREATE INDEX auth_browser_sessions_owner ON auth_browser_sessions (user_id, token_version, last_seen_at);
CREATE INDEX auth_browser_sessions_expiry ON auth_browser_sessions (expires_at);
