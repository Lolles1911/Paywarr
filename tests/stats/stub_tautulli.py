"""A stand-in for Tautulli's API v2 (GET /api/v2?apikey=...&cmd=...), written
from Tautulli's source (plexpy/webserve.py, api2.py): every answer is
{"response": {"result": "success"|"error", "message": ..., "data": ...}};
a wrong key answers "Invalid apikey". History is newest first, filtered by
user_id and "after" (YYYY-MM-DD), paged by start and length.
"""

from datetime import datetime, timedelta, timezone


def fresh() -> dict:
    return {"key": "tau_test", "server_name": "Home Plex", "connected": True, "users": [], "history": [], "sessions": [],
            "recent": [], "libraries": [], "terminated": [], "asked": []}


def ok(data):
    return 200, {"response": {"result": "success", "message": None, "data": data}}, {}


def handle(state: dict, query: dict):
    t = state.setdefault("tautulli", fresh())
    if query.get("apikey") != t["key"]:
        return 200, {"response": {"result": "error", "message": "Invalid apikey", "data": {}}}, {}
    cmd = query.get("cmd", "")
    t["asked"].append(cmd)
    if cmd == "get_server_info":
        return ok({"pms_name": t["server_name"], "pms_version": "1.41.0"})
    if cmd == "server_status":
        return ok({"result": "success", "connected": t["connected"]})
    if cmd == "get_users":
        return ok(t["users"])
    if cmd == "get_activity":
        return ok({"stream_count": str(len(t["sessions"])), "sessions": t["sessions"]})
    if cmd == "terminate_session":
        t["terminated"].append({k: query.get(k) for k in ("session_id", "session_key", "message") if k in query})
        return ok({})
    if cmd == "get_history":
        rows = sorted(t["history"], key=lambda r: r["started"], reverse=True)
        if "user_id" in query:
            rows = [r for r in rows if str(r.get("user_id")) == query["user_id"]]
        if "after" in query:
            after = datetime.strptime(query["after"], "%Y-%m-%d").replace(tzinfo=timezone.utc).timestamp()
            rows = [r for r in rows if r["started"] >= after]
        start, length = int(query.get("start", 0)), int(query.get("length", 25))
        return ok({"recordsFiltered": len(rows), "data": rows[start:start + length]})
    if cmd == "get_user_watch_time_stats":
        rows = [r for r in t["history"] if str(r.get("user_id")) == query.get("user_id")]
        now = datetime.now(timezone.utc).timestamp()
        out = []
        for days in [int(d) for d in query.get("query_days", "1,7,30,0").split(",")]:
            inside = [r for r in rows if days == 0 or r["started"] >= now - days * 86400]
            out.append({"query_days": days, "total_plays": len(inside), "total_time": sum(int(r.get("play_duration", 0)) for r in inside)})
        return ok(out)
    if cmd == "get_plays_by_date":
        if not t.get("plays_by_date", True):
            return 200, {"response": {"result": "error", "message": "Unknown command: get_plays_by_date", "data": {}}}, {}
        # As plexpy/graphs.py get_total_plays_per_day: one date per day up to today, a series per library type and "Total".
        days = int(query.get("time_range", "30") or 30)
        today = datetime.now(timezone.utc).date()
        dates = [(today - timedelta(days=d)).isoformat() for d in range(days - 1, -1, -1)]
        rows = [r for r in t["history"] + t.get("old_history", []) if not query.get("user_id") or str(r.get("user_id")) == query["user_id"]]
        def count(kind):
            return [sum(1 for r in rows if r.get("media_type") == kind and datetime.fromtimestamp(r["started"], timezone.utc).date().isoformat() == d) for d in dates]
        tv, movies = count("episode"), count("movie")
        return ok({"categories": dates, "series": [{"name": "TV", "data": tv}, {"name": "Movies", "data": movies},
                                                   {"name": "Total", "data": [a + b for a, b in zip(tv, movies)]}]})
    if cmd == "get_recently_added":
        rows = sorted(t["recent"], key=lambda r: int(r["added_at"]), reverse=True)
        if query.get("media_type"):
            kinds = {"movie": {"movie"}, "show": {"show", "season", "episode"}}.get(query["media_type"], {query["media_type"]})
            rows = [r for r in rows if r["media_type"] in kinds]
        start, count = int(query.get("start", 0)), int(query.get("count", 0))
        return ok({"recently_added": rows[start:start + count]})
    if cmd == "get_libraries":
        return ok(t["libraries"])
    if cmd == "pms_image_proxy":
        if query.get("rating_key") == "42":
            return 200, b"\x89PNG\r\n\x1a\nfake", {"Content-Type": "image/png"}
        return 200, b"", {"Content-Type": "text/html"}
    return 200, {"response": {"result": "error", "message": "Unknown command: " + cmd, "data": {}}}, {}
