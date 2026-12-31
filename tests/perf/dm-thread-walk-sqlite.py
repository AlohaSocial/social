#!/usr/bin/env python3
# SPDX-FileCopyrightText: 2026 Aloha Social contributors
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Compare the old and root-aware direct thread walks with real SQLite queries.

This is an isolated SQL microbenchmark, not a Nextcloud HTTP or hydration
benchmark. It uses only an in-memory synthetic fixture, no configuration.
"""

import argparse
import hashlib
import json
import platform
import sqlite3
import statistics
import time

WIDTH = 200
DEPTH = 20
HOST = "https://benchmark.invalid/"
SCHEMA = """
CREATE TABLE social_stream (
    id TEXT NOT NULL, id_prim TEXT PRIMARY KEY, nid INTEGER NOT NULL,
    in_reply_to TEXT, root_prim TEXT, in_reply_to_prim TEXT
);
CREATE INDEX social_s_root ON social_stream(root_prim);
CREATE INDEX in_reply_to_prim ON social_stream(in_reply_to_prim);
CREATE INDEX social_s_nid ON social_stream(nid);
CREATE TABLE social_stream_dest (
    id INTEGER PRIMARY KEY, stream_id TEXT, actor_id TEXT,
    type TEXT, subtype TEXT, nid INTEGER
);
CREATE UNIQUE INDEX sat ON social_stream_dest(stream_id, actor_id, type);
CREATE INDEX social_sd_at ON social_stream_dest(actor_id, type);
CREATE INDEX social_sd_atn ON social_stream_dest(actor_id, type, nid);
"""
COLS = "s.id,s.id_prim,s.nid,s.in_reply_to"
DIRECT = (
    "EXISTS (SELECT 1 FROM social_stream_dest d "
    "WHERE d.stream_id=s.id_prim AND d.type=?)"
)


def prim(value):
    return hashlib.md5(value.encode()).hexdigest()


def uri(i):
    return HOST + "notes/" + str(i)


def seed(conn, notes):
    """100 messages/thread, skewed principal, group recipients, and stale roots."""
    conn.executescript(SCHEMA)
    for start in range(0, notes, 1000):
        posts, dest = [], []
        for i in range(start, min(start + 1000, notes)):
            thread, offset = divmod(i, 100)
            root = uri(thread * 100)
            parent = uri(i - 1) if offset else ""
            # One in nineteen messages has no backfilled root; some stored
            # roots are stale (the message was not yet attached to its root).
            stored = None if offset % 19 == 18 else (
                prim(uri(i)) if offset % 23 == 22 else prim(root)
            )
            posts.append((uri(i), prim(uri(i)), i + 1, parent,
                          stored, prim(parent) if parent else ""))
            members = [HOST + "users/peer" + str(thread)]
            # The main reader joins halfway through every fifth thread.
            if thread % 5 or offset >= 50:
                members.append(HOST + "users/reader")
            # A common group participant sees a subset, never the whole thread.
            if offset % 3 == 0:
                members.append(HOST + "users/group" + str(thread % 7))
            for member in members:
                dest.append((prim(uri(i)), prim(member), "dm", "", i + 1))
            # Non-dm rows must never confer direct-message access.
            dest.append((prim(uri(i)), prim(HOST + "users/outsider"), "recipient", "to", i + 1))
        conn.executemany("INSERT INTO social_stream VALUES (?,?,?,?,?,?)", posts)
        conn.executemany(
            "INSERT INTO social_stream_dest(stream_id,actor_id,type,subtype,nid) VALUES (?,?,?,?,?)", dest
        )
    conn.execute("ANALYZE")


def placeholders(count):
    return ",".join("?" * count)


def walk(conn, root_id, actor, optimized):
    """Mirror ConversationsRequest::getThreadFor's statements and bounds."""
    root_prim = prim(root_id)
    metrics = {"queries": 0, "rows": 0, "reply_rows": 0}

    def query(sql, params, reply=False):
        rows = conn.execute(sql, params).fetchall()
        metrics["queries"] += 1
        metrics["rows"] += len(rows)
        if reply:
            metrics["reply_rows"] += len(rows)
        return rows

    root = query(
        f"SELECT {COLS} FROM social_stream s WHERE s.id_prim IN (?) AND {DIRECT}",
        (root_prim, "dm"),
    )
    if not root:
        return {}, metrics
    thread = {row[0]: row for row in root}
    rooted = query(
        f"SELECT {COLS} FROM social_stream s WHERE s.root_prim=? AND {DIRECT} ORDER BY s.nid DESC LIMIT ?",
        (root_prim, "dm", WIDTH),
    )
    for row in rooted:
        thread.setdefault(row[0], row)
    parents = list(thread)
    for _ in range(DEPTH):
        remaining = WIDTH - len(thread)
        if not parents or remaining <= 0:
            break
        sql = (
            f"SELECT {COLS} FROM social_stream s "
            f"WHERE s.in_reply_to_prim IN ({placeholders(len(parents))}) AND {DIRECT}"
        )
        params = [*(prim(parent) for parent in parents), "dm"]
        if optimized and len(rooted) < WIDTH:
            sql += " AND (s.root_prim IS NULL OR s.root_prim <> ?)"
            params.append(root_prim)
        rows = query(sql + " LIMIT ?", [*params, remaining], reply=True)
        parents = []
        for row in rows:
            if row[0] not in thread:
                thread[row[0]] = row
                parents.append(row[0])
    ids = list(thread)
    visible = query(
        f"SELECT {COLS} FROM social_stream s INNER JOIN social_stream_dest sd "
        "ON sd.stream_id=s.id_prim AND sd.actor_id=? AND sd.type=? "
        f"WHERE s.id_prim IN ({placeholders(len(ids))}) LIMIT ?",
        [prim(actor), "dm", *(prim(id) for id in ids), len(ids)],
    )
    return {row[0]: row for row in visible}, metrics


def verify_crowded_thread():
    """A nearly full stored-root set leaves capacity for genuinely new rows."""
    conn = sqlite3.connect(":memory:")
    conn.executescript(SCHEMA)
    actor = HOST + "users/reader"
    root = uri(0)
    for i in range(211):
        identifier = uri(i)
        parent = root if i else ""
        stored = prim(root) if i < 190 else None
        conn.execute(
            "INSERT INTO social_stream VALUES (?,?,?,?,?,?)",
            (identifier, prim(identifier), i + 1, parent,
             stored, prim(parent) if parent else ""),
        )
        conn.execute(
            "INSERT INTO social_stream_dest(stream_id,actor_id,type,subtype,nid) VALUES (?,?,?,?,?)",
            (prim(identifier), prim(actor), "recipient" if i == 210 else "dm", "", i + 1),
        )
    baseline, _ = walk(conn, root, actor, False)
    candidate, _ = walk(conn, root, actor, True)
    assert len(candidate) == WIDTH
    assert {uri(i) for i in range(190)} <= set(candidate)
    assert uri(210) not in candidate
    for optimized in (False, True):
        denied, _ = walk(conn, root, HOST + "users/outsider", optimized)
        assert not denied
    return {"baseline_visible": len(baseline), "candidate_visible": len(candidate),
            "width_cap": WIDTH, "public_reply_excluded": True}


def p95(values):
    return sorted(values)[(95 * len(values) + 99) // 100 - 1]


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("--notes", type=int, default=100_000)
    parser.add_argument("--threads", type=int, default=100)
    args = parser.parse_args()
    if not 100 <= args.notes <= 1_000_000 or args.notes % 100:
        parser.error("--notes must be a multiple of 100 between 100 and 1000000")
    if not 1 <= args.threads <= args.notes // 100:
        parser.error("--threads must be between 1 and the number of threads")
    conn = sqlite3.connect(":memory:")
    seed(conn, args.notes)
    samples = {"baseline": [], "candidate": []}
    totals = {
        label: {"queries": 0, "rows": 0, "reply_rows": 0} for label in samples
    }
    selected = args.notes // 100
    late_join_samples = 0
    group_samples = 0
    # Cover the full fixture, not merely consecutive rows from one hot region.
    for index in range(args.threads):
        thread = index * selected // args.threads + index % max(1, selected // args.threads)
        root = uri(thread * 100)
        actor = HOST + ("users/reader" if index % 2 == 0 else "users/group" + str(thread % 7))
        late_join_samples += int(index % 2 == 0 and thread % 5 == 0)
        group_samples += int(index % 2 == 1)
        expected = set()
        for offset in range(100):
            if index % 2 == 0:
                if thread % 5 or offset >= 50:
                    expected.add(uri(thread * 100 + offset))
            elif offset % 3 == 0:
                expected.add(uri(thread * 100 + offset))
        # Warm both paths equally; time alternates to mitigate order effects.
        for optimized in (False, True):
            visible, _ = walk(conn, root, actor, optimized)
            assert set(visible) == expected
        results = {}
        for optimized in (bool(index % 2), not bool(index % 2)):
            label = "candidate" if optimized else "baseline"
            started = time.perf_counter_ns()
            visible, metrics = walk(conn, root, actor, optimized)
            samples[label].append((time.perf_counter_ns() - started) / 1e6)
            results[label] = visible
            for key, value in metrics.items():
                totals[label][key] += value
        assert results["baseline"] == results["candidate"]
        for optimized in (False, True):
            outsider, _ = walk(conn, root, HOST + "users/outsider", optimized)
            assert not outsider
    print(json.dumps({
        "method": "in-memory SQL thread walk, warmed and alternated, not app latency",
        "python": platform.python_version(),
        "sqlite": sqlite3.sqlite_version,
        "posts": args.notes,
        "threads": args.notes // 100,
        "recipient_rows": conn.execute("SELECT COUNT(*) FROM social_stream_dest").fetchone()[0],
        "timed_threads": args.threads,
        "late_join_samples": late_join_samples,
        "group_samples": group_samples,
        "exact_visible_results": True,
        "outsider_denied_in_both_paths": True,
        "crowded_thread": verify_crowded_thread(),
        "results": {
            label: {
                **totals[label],
                "p50_ms": round(statistics.median(values), 4),
                "p95_ms": round(p95(values), 4),
            }
            for label, values in samples.items()
        },
    }, indent=2))


if __name__ == "__main__":
    main()
