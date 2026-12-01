-- CosmoCoffee site.db schema. All times are integer Unix seconds (computed in PHP).
-- Legacy phpBB ids are kept (users, forums, topics, posts, attachments) so legacy URLs map directly.

CREATE TABLE settings (
    name  TEXT PRIMARY KEY,
    value TEXT NOT NULL
);

CREATE TABLE users (
    id              INTEGER PRIMARY KEY,
    username        TEXT NOT NULL,
    username_clean  TEXT NOT NULL UNIQUE,          -- lower-cased, for case-insensitive login
    email           TEXT NOT NULL DEFAULT '',
    email_clean     TEXT NOT NULL DEFAULT '',      -- lower-cased
    password_hash   TEXT NOT NULL DEFAULT '',
    status          TEXT NOT NULL DEFAULT 'active' CHECK (status IN ('active','inactive','banned')),
    inactive_reason INTEGER NOT NULL DEFAULT 0,    -- phpBB: 1 register, 2 profile change, 3 manual, 4 remind
    role            TEXT NOT NULL DEFAULT 'user' CHECK (role IN ('user','moderator','admin')),
    registered      INTEGER NOT NULL DEFAULT 0,
    last_visit      INTEGER NOT NULL DEFAULT 0,
    post_count      INTEGER NOT NULL DEFAULT 0,
    signature       TEXT NOT NULL DEFAULT '',      -- BBCode source
    signature_html  TEXT NOT NULL DEFAULT '',
    timezone        TEXT NOT NULL DEFAULT '',
    accept_date     INTEGER NOT NULL DEFAULT 0     -- terms accepted
);
CREATE INDEX users_email ON users(email_clean);

CREATE TABLE user_profile (
    user_id    INTEGER PRIMARY KEY REFERENCES users(id) ON DELETE CASCADE,
    arxives    TEXT NOT NULL DEFAULT '',   -- comma list of arXiv categories ('' = site default)
    keywords   TEXT NOT NULL DEFAULT '',   -- comma list of keyword regex fragments ('' = site default)
    mirror     TEXT NOT NULL DEFAULT '',
    interests  TEXT NOT NULL DEFAULT '',
    occupation TEXT NOT NULL DEFAULT '',
    location   TEXT NOT NULL DEFAULT '',
    website    TEXT NOT NULL DEFAULT ''
);

CREATE TABLE login_tokens (
    id             INTEGER PRIMARY KEY,
    selector       TEXT NOT NULL UNIQUE,
    validator_hash TEXT NOT NULL,
    user_id        INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    created        INTEGER NOT NULL,
    last_used      INTEGER NOT NULL,
    expires        INTEGER NOT NULL,
    persistent     INTEGER NOT NULL DEFAULT 1,   -- 0 = "remember me" unticked: session cookie, 1 day idle
    user_agent     TEXT NOT NULL DEFAULT '',
    ip             TEXT NOT NULL DEFAULT '',
    legacy         INTEGER NOT NULL DEFAULT 0    -- 1 = imported phpbb_sessions_keys row (validator_hash = md5(key))
);
CREATE INDEX login_tokens_user ON login_tokens(user_id);
CREATE INDEX login_tokens_expires ON login_tokens(expires);

-- One-time tokens for password reset and email activation. Only a hash is stored.
CREATE TABLE user_tokens (
    id         INTEGER PRIMARY KEY,
    user_id    INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    purpose    TEXT NOT NULL CHECK (purpose IN ('reset','activate')),
    token_hash TEXT NOT NULL,
    created    INTEGER NOT NULL,
    expires    INTEGER NOT NULL
);
CREATE INDEX user_tokens_user ON user_tokens(user_id, purpose);

CREATE TABLE valid_domains (
    id      INTEGER PRIMARY KEY,
    pattern TEXT NOT NULL UNIQUE      -- e.g. *.ac.uk, matched against the whole email address
);

CREATE TABLE forums (
    id          INTEGER PRIMARY KEY,
    name        TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',   -- BBCode source
    description_html TEXT NOT NULL DEFAULT '',
    position    INTEGER NOT NULL DEFAULT 0,
    in_nav      INTEGER NOT NULL DEFAULT 0, -- shown in navigation / index
    access      TEXT NOT NULL DEFAULT 'public' CHECK (access IN ('public','registered','staff')),
    readonly    INTEGER NOT NULL DEFAULT 0, -- no new topics/replies (hidden legacy forums)
    topic_count INTEGER NOT NULL DEFAULT 0,
    post_count  INTEGER NOT NULL DEFAULT 0,
    last_post_id INTEGER NOT NULL DEFAULT 0
);

CREATE TABLE papers (
    id         INTEGER PRIMARY KEY,
    arxiv_tag  TEXT NOT NULL UNIQUE,
    title      TEXT NOT NULL DEFAULT '',
    authors    TEXT NOT NULL DEFAULT '',
    url        TEXT NOT NULL DEFAULT '',
    comments   TEXT NOT NULL DEFAULT '',
    abstract   TEXT NOT NULL DEFAULT ''
);

CREATE TABLE topics (
    id               INTEGER PRIMARY KEY,
    forum_id         INTEGER NOT NULL REFERENCES forums(id),
    title            TEXT NOT NULL,
    author_id        INTEGER NOT NULL DEFAULT 0,
    author_name      TEXT NOT NULL DEFAULT '',
    created          INTEGER NOT NULL,
    first_post_id    INTEGER NOT NULL DEFAULT 0,
    last_post_id     INTEGER NOT NULL DEFAULT 0,
    last_post_time   INTEGER NOT NULL DEFAULT 0,
    last_poster_id   INTEGER NOT NULL DEFAULT 0,
    last_poster_name TEXT NOT NULL DEFAULT '',
    reply_count      INTEGER NOT NULL DEFAULT 0,   -- visible posts - 1
    views            INTEGER NOT NULL DEFAULT 0,
    locked           INTEGER NOT NULL DEFAULT 0,
    sticky           INTEGER NOT NULL DEFAULT 0,   -- phpBB topic_type > 0 (sticky/announce)
    visible          INTEGER NOT NULL DEFAULT 1,   -- phpBB topic_visibility = 1
    paper_id         INTEGER REFERENCES papers(id)
);
CREATE INDEX topics_forum ON topics(forum_id, visible, sticky, last_post_time);
CREATE INDEX topics_last ON topics(visible, last_post_time);
CREATE INDEX topics_paper ON topics(paper_id);

CREATE TABLE posts (
    id            INTEGER PRIMARY KEY,
    topic_id      INTEGER NOT NULL REFERENCES topics(id),
    forum_id      INTEGER NOT NULL,
    author_id     INTEGER NOT NULL DEFAULT 0,
    author_name   TEXT NOT NULL DEFAULT '',
    created       INTEGER NOT NULL,
    subject       TEXT NOT NULL DEFAULT '',
    body_source   TEXT NOT NULL,       -- BBCode
    body_html     TEXT NOT NULL,       -- cached render of body_source (whitelist renderer)
    edited        INTEGER NOT NULL DEFAULT 0,
    edit_count    INTEGER NOT NULL DEFAULT 0,
    edit_user_id  INTEGER NOT NULL DEFAULT 0,
    visible       INTEGER NOT NULL DEFAULT 1,
    ip            TEXT NOT NULL DEFAULT ''
);
CREATE INDEX posts_topic ON posts(topic_id, visible, created, id);
CREATE INDEX posts_author ON posts(author_id, created);
CREATE INDEX posts_created ON posts(created);

CREATE VIRTUAL TABLE posts_fts USING fts5(subject, body, tokenize = 'porter unicode61');

CREATE TABLE attachments (
    id                INTEGER PRIMARY KEY,
    post_id           INTEGER NOT NULL DEFAULT 0,   -- 0 = orphan (uploaded, post not yet saved)
    topic_id          INTEGER NOT NULL DEFAULT 0,
    poster_id         INTEGER NOT NULL DEFAULT 0,
    physical_filename TEXT NOT NULL UNIQUE,
    real_filename     TEXT NOT NULL,
    mimetype          TEXT NOT NULL,
    filesize          INTEGER NOT NULL DEFAULT 0,
    filetime          INTEGER NOT NULL DEFAULT 0,
    comment           TEXT NOT NULL DEFAULT '',
    download_count    INTEGER NOT NULL DEFAULT 0
);
CREATE INDEX attachments_post ON attachments(post_id);

CREATE TABLE topic_watch (
    user_id   INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    topic_id  INTEGER NOT NULL,
    notified  INTEGER NOT NULL DEFAULT 0,   -- 1 = emailed, no more mails until the user views the topic
    PRIMARY KEY (topic_id, user_id)
) WITHOUT ROWID;
CREATE INDEX topic_watch_user ON topic_watch(user_id);

CREATE TABLE forum_watch (
    user_id   INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    forum_id  INTEGER NOT NULL,
    notified  INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (forum_id, user_id)
) WITHOUT ROWID;

CREATE TABLE journal_clubs (
    id          INTEGER PRIMARY KEY,
    name        TEXT NOT NULL,
    description TEXT NOT NULL DEFAULT '',
    shortname   TEXT NOT NULL DEFAULT ''
);
CREATE UNIQUE INDEX journal_clubs_name ON journal_clubs(name COLLATE NOCASE);

CREATE TABLE club_members (
    club_id INTEGER NOT NULL REFERENCES journal_clubs(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    manager INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (club_id, user_id)
) WITHOUT ROWID;
CREATE INDEX club_members_user ON club_members(user_id);

CREATE TABLE club_paper_status (
    club_id   INTEGER NOT NULL REFERENCES journal_clubs(id) ON DELETE CASCADE,
    arxiv_tag TEXT NOT NULL,
    status    INTEGER NOT NULL DEFAULT 0,   -- 0 current, 1 old (read), 2 ignored
    PRIMARY KEY (club_id, arxiv_tag)
) WITHOUT ROWID;

CREATE TABLE bookmarks (
    id            INTEGER PRIMARY KEY,
    user_id       INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    arxiv_tag     TEXT NOT NULL,
    note          TEXT NOT NULL DEFAULT '',
    club_id       INTEGER NOT NULL DEFAULT 0,     -- 0 = not shared with a club
    bookmarked_at INTEGER NOT NULL DEFAULT 0,
    paper_date    TEXT NOT NULL DEFAULT '',       -- YYYY-MM-DD announcement date (avoids cross-db joins)
    UNIQUE (user_id, arxiv_tag)
);
CREATE INDEX bookmarks_user_date ON bookmarks(user_id, paper_date);
CREATE INDEX bookmarks_tag ON bookmarks(arxiv_tag);
CREATE INDEX bookmarks_paper_date ON bookmarks(paper_date);
CREATE INDEX bookmarks_club ON bookmarks(club_id, arxiv_tag);

CREATE TABLE bookmark_tags (
    id      INTEGER PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    tag     TEXT NOT NULL,
    UNIQUE (user_id, tag)
);

CREATE TABLE bookmark_tag_links (
    bookmark_id INTEGER NOT NULL REFERENCES bookmarks(id) ON DELETE CASCADE,
    tag_id      INTEGER NOT NULL REFERENCES bookmark_tags(id) ON DELETE CASCADE,
    PRIMARY KEY (bookmark_id, tag_id)
) WITHOUT ROWID;
CREATE INDEX bookmark_tag_links_tag ON bookmark_tag_links(tag_id);
