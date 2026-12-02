#!/usr/bin/env python3
"""
Generate a WordPress plugin changelog entry from the diff/commits since the last release.

Usage:
    python generate_release_notes.py <diff_file> <tag> [commits_file]

Environment variables (all optional):
    AI_API_KEY  - API key for the AI service
    AI_API_URL  - URL of the AI endpoint
    AI_MODEL    - Model identifier (default: gemini-3-flash-preview:cloud)

Behaviour:
    When the AI service is configured and reachable, the entry is written by the model.
    When it is not configured, or the call fails, the entry falls back to a deterministic
    list built from the commit subjects - so a release is never blocked and an API error
    can never end up inside the changelog.

Output format follows WordPress plugin changelog conventions:
    = X.Y.Z YYYY-MM-DD =
    * Added - ...
    * Fixed - ...
    * Changed - ...
"""

import datetime
import os
import re
import sys

try:  # requests is present on GitHub runners; keep the fallback usable without it.
    import requests
except ImportError:  # pragma: no cover
    requests = None

MAX_DIFF_SIZE = 50000
MAX_FALLBACK_BULLETS = 15

PROMPT_TEMPLATE = """You are a technical writer preparing changelog entries for a WordPress plugin.

Version: {tag}

Git diff since previous release (showing actual code changes):
{commits_text}

Generate a WordPress plugin changelog entry following this EXACT format:

= VERSION DATE =
* Added - [new features, user-facing additions]
* Fixed - [bug fixes]
* Changed - [improvements, refactors, dependency updates]
* Removed - [only if something was actually removed]

Rules:
- Use "Added" for new features, "Fixed" for bug fixes, "Changed" for improvements.
- Write in plain language that merchants (non-engineers) can understand.
- Group related changes under single bullets.
- Focus on actual code changes in the diff, not just commit messages.
- Skip internal-only refactors that don't affect users.
- Each bullet must start with "* Added -", "* Fixed -", or "* Changed -".
- The first line must be "= {tag} <today's date> =" in YYYY-MM-DD format.
- Return ONLY the changelog content, no markdown code blocks, no extra text.
"""


def header(tag: str, today: str) -> str:
    return f"= {tag} {today} ="


def normalise_entry(raw: str, tag: str, today: str) -> str:
    """Force the entry to start with the correct header and keep only changelog lines."""
    lines = [line.rstrip() for line in (raw or "").splitlines()]
    bullets = [line for line in lines if line.lstrip().startswith("*")]
    if not bullets:
        return ""
    # Keep the model's wording but rebuild the header, so a hallucinated date or an
    # accidentally doubled "=" cannot reach the release.
    return header(tag, today) + "\n" + "\n".join(bullets)


# Conventional-commit prefix -> changelog verb used by WordPress plugins.
VERB_BY_TYPE = {
    "feat": "Added",
    "feature": "Added",
    "fix": "Fixed",
    "bugfix": "Fixed",
    "hotfix": "Fixed",
    "perf": "Changed",
    "refactor": "Changed",
    "chore": "Changed",
    "docs": "Changed",
    "ci": "Changed",
    "build": "Changed",
    "test": "Changed",
    "style": "Changed",
}
COMMIT_RE = re.compile(r"^(?P<type>[a-z]+)(?:\([^)]*\))?!?:\s*(?P<rest>.+)$", re.IGNORECASE)


def clean_subject(subject: str) -> tuple:
    """Return (verb, text) for one commit subject."""
    subject = subject.strip().lstrip("-").strip()
    # Drop a trailing "(#123)" / " (#123)" PR reference.
    subject = re.sub(r"\s*\(#\d+\)\s*$", "", subject).strip()
    match = COMMIT_RE.match(subject)
    if match:
        verb = VERB_BY_TYPE.get(match.group("type").lower(), "Changed")
        rest = match.group("rest").strip()
        if rest:
            return verb, rest[0].upper() + rest[1:]
    return "Changed", subject[:1].upper() + subject[1:] if subject else subject


def fallback_entry(commits_text: str, tag: str, today: str) -> str:
    """Deterministic entry built from commit subjects."""
    subjects = []
    for line in (commits_text or "").splitlines():
        line = line.strip()
        if not line.startswith("- "):
            continue
        subject = line[2:]
        low = subject.lower()
        if low.startswith(("merge ", "chore(release)", "release:")):
            continue
        subjects.append(subject)

    seen = set()
    bullets = []
    for subject in subjects:
        verb, text = clean_subject(subject)
        if not text:
            continue
        bullet = f"* {verb} - {text}"
        if bullet in seen:
            continue
        seen.add(bullet)
        bullets.append(bullet)
        if len(bullets) == MAX_FALLBACK_BULLETS:
            break

    if not bullets:
        bullets = ["* Changed - Maintenance release."]

    return header(tag, today) + "\n" + "\n".join(bullets)


def ask_ai(prompt: str, api_key: str, api_url: str, model: str) -> str:
    """Return the model's answer, or raise if the service is unusable."""
    if requests is None:
        raise RuntimeError("the requests module is not installed")
    response = requests.post(
        api_url,
        headers={"Authorization": f"Bearer {api_key}", "Content-Type": "application/json"},
        json={"model": model, "prompt": prompt, "stream": False},
        timeout=120,
    )
    response.raise_for_status()
    return (response.json() or {}).get("response", "")


def main() -> int:
    if len(sys.argv) < 3:
        print("Usage: python generate_release_notes.py <diff_file> <tag> [commits_file]")
        return 1

    diff_file = sys.argv[1]
    tag = sys.argv[2]
    commits_file = sys.argv[3] if len(sys.argv) > 3 else diff_file

    if not os.path.exists(diff_file):
        print(f"Error: diff file '{diff_file}' not found.", file=sys.stderr)
        return 1

    with open(diff_file, "r", encoding="utf-8", errors="replace") as handle:
        diff_text = handle.read()
    if len(diff_text) > MAX_DIFF_SIZE:
        diff_text = diff_text[:MAX_DIFF_SIZE] + "\n\n... (diff truncated for size) ..."

    commits_text = diff_text
    if commits_file != diff_file and os.path.exists(commits_file):
        with open(commits_file, "r", encoding="utf-8", errors="replace") as handle:
            commits_text = handle.read()

    today = datetime.date.today().isoformat()
    api_key = os.getenv("AI_API_KEY")
    api_url = os.getenv("AI_API_URL")
    model = os.getenv("AI_MODEL", "gemini-3-flash-preview:cloud")

    if api_key and api_url:
        try:
            raw = ask_ai(PROMPT_TEMPLATE.format(tag=tag, commits_text=diff_text), api_key, api_url, model)
            entry = normalise_entry(raw, tag, today)
            if entry:
                print(entry)
                return 0
            print("Warning: the AI answer contained no changelog bullets; using the commit fallback.", file=sys.stderr)
        except Exception as exc:  # noqa: BLE001 - any failure falls back, never into the changelog
            print(f"Warning: AI changelog unavailable ({exc}); using the commit fallback.", file=sys.stderr)
    else:
        print("Warning: AI changelog not configured (AI_API_KEY / AI_API_URL); using the commit fallback.", file=sys.stderr)

    print(fallback_entry(commits_text, tag, today))
    return 0


if __name__ == "__main__":
    sys.exit(main())
