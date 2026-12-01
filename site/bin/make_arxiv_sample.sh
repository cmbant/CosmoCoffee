#!/usr/bin/env bash
# Build a small arxiv SQLite fixture for development/tests from a full arxiv.db.
#
# The source is opened read-only and immutable (no -wal/-shm files, no copy).
# Usage (from site/): bin/make_arxiv_sample.sh [SOURCE_DB] [OUT_DB] [DAYS]
#   defaults: ../data/arxiv.db  tests/fixtures/arxiv_sample.db  10
set -euo pipefail

src=$(realpath "${1:-../data/arxiv.db}")
out="${2:-tests/fixtures/arxiv_sample.db}"
days="${3:-10}"

[ -f "$src" ] || { echo "Source not found: $src" >&2; exit 1; }
mkdir -p "$(dirname "$out")"
rm -f "$out"

sqlite3 "$out" <<SQL
ATTACH 'file:${src}?mode=ro&immutable=1' AS src;

CREATE TABLE ARXIV_NEW (
    arxiv_tag VARCHAR(32) PRIMARY KEY, date DATE, arxiv VARCHAR(16),
    number VARCHAR(16), title VARCHAR(512), authors TEXT, comments TEXT, abstract TEXT);
CREATE TABLE ARXIV_REPLACE (
    arxiv_tag VARCHAR(32) PRIMARY KEY, date DATE, arxiv VARCHAR(16),
    number VARCHAR(16), title VARCHAR(512), authors TEXT, comments TEXT);

-- Most recent N distinct announcement dates, cosmology-relevant categories only.
CREATE TEMP TABLE pick_dates AS
    SELECT DISTINCT date FROM src.ARXIV_NEW ORDER BY date DESC LIMIT ${days};

INSERT INTO ARXIV_NEW SELECT * FROM src.ARXIV_NEW
 WHERE date IN (SELECT date FROM pick_dates)
   AND (arxiv LIKE 'astro-ph%' OR arxiv IN ('gr-qc', 'hep-ph', 'hep-th'));

INSERT INTO ARXIV_REPLACE SELECT * FROM src.ARXIV_REPLACE
 WHERE date IN (SELECT date FROM pick_dates)
   AND (arxiv LIKE 'astro-ph%' OR arxiv IN ('gr-qc', 'hep-ph', 'hep-th'));

DETACH src;

CREATE INDEX idx_arxiv_new_date ON ARXIV_NEW(date);
CREATE INDEX idx_arxiv_replace_date ON ARXIV_REPLACE(date);
CREATE INDEX idx_arxiv_new_arxiv_date ON ARXIV_NEW(arxiv, date);
CREATE INDEX idx_arxiv_replace_arxiv_date ON ARXIV_REPLACE(arxiv, date);
VACUUM;

SELECT 'ARXIV_NEW', count(*), min(date), max(date) FROM ARXIV_NEW;
SELECT 'ARXIV_REPLACE', count(*) FROM ARXIV_REPLACE;
SELECT arxiv, count(*) FROM ARXIV_NEW GROUP BY arxiv ORDER BY 2 DESC;
SQL

ls -lh "$out"
