-- Optional last day (UTC, 'YYYY-MM-DD', inclusive) a job/meeting topic is shown; '' = no limit.
ALTER TABLE topics ADD COLUMN show_until TEXT NOT NULL DEFAULT '';
