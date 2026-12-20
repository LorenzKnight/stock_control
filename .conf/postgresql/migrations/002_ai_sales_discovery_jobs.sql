-- AI SALES: Asynchronous prospect discovery jobs

CREATE TABLE IF NOT EXISTS sales_discovery_jobs (
    sales_discovery_job_id SERIAL PRIMARY KEY,

    user_id INTEGER NOT NULL
        REFERENCES users(user_id)
        ON DELETE CASCADE,

    request_key VARCHAR(64) NOT NULL,

    request_payload JSONB NOT NULL,

    result_payload JSONB NULL,

    status VARCHAR(20) NOT NULL DEFAULT 'PENDING'
        CHECK (
            status IN (
                'PENDING', 'PROCESSING',
                'COMPLETED', 'FAILED'
            )
        ),

    attempts INTEGER NOT NULL DEFAULT 0
        CHECK (attempts >= 0),

    next_attempt_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    claimed_at TIMESTAMP NULL,

    claim_token VARCHAR(64) NULL,

    last_error TEXT NULL,

    created_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    updated_at TIMESTAMP NOT NULL
        DEFAULT CURRENT_TIMESTAMP,

    completed_at TIMESTAMP NULL,

    UNIQUE (user_id, request_key)
);

CREATE INDEX IF NOT EXISTS idx_sales_discovery_jobs_pending
ON sales_discovery_jobs (
    next_attempt_at,
    sales_discovery_job_id
)
WHERE status = 'PENDING';

CREATE INDEX IF NOT EXISTS idx_sales_discovery_jobs_processing
ON sales_discovery_jobs (claimed_at)
WHERE status = 'PROCESSING';

CREATE INDEX IF NOT EXISTS idx_sales_discovery_jobs_user
ON sales_discovery_jobs (user_id, created_at DESC);
