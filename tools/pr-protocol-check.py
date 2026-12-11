#!/usr/bin/env python3
"""Fail a pull request whose body drops the actor-critic fields.

The fields are Actor, Critic, Critic verdict/score, and All MUSTs fixed.
The critic must be a different party from the actor. A blank value, or a
value that is only an HTML comment, counts as missing. Dependabot is exempt:
it opens dependency PRs and does not follow the template.

  python3 tools/pr-protocol-check.py --self-test
  PR_BODY=... PR_AUTHOR=... python3 tools/pr-protocol-check.py

Exit 0 = pass. Exit 1 = the body does not satisfy the protocol.
"""

import os
import re
import sys

COMMENT = re.compile(r"<!--.*?-->", re.DOTALL)
# List markers and bold/italic stars, then the label, then a colon.
FIELD = r"(?im)^[ \t>*-]*{label}[ \t]*:[ \t]*(.*?)\s*$"
LABELS = {
    "actor": r"actor",
    # "Critic verdict" is a different field. Do not let it fill Critic.
    "critic": r"critic(?![ \t]+verdict\b)",
    "verdict": r"critic[ \t]+verdict(?:[ \t]*/[ \t]*|[ \t]+)score",
    "musts": r"all[ \t]+musts[ \t]+fixed",
}
TITLES = {
    "actor": "Actor",
    "critic": "Critic",
    "verdict": "Critic verdict/score",
    "musts": "All MUSTs fixed",
}


def norm(value):
    return " ".join(value.casefold().split())


def dependabot(author):
    # The GitHub login, not a prefix. A person whose name merely starts with
    # the word is not the bot, and their pull request still needs the fields.
    name = (author or "").strip().casefold()
    return name in {"dependabot[bot]", "dependabot-preview[bot]", "dependabot"}


def fields(body):
    text = COMMENT.sub("", body or "")
    found = {}
    for key, label in LABELS.items():
        match = re.search(FIELD.format(label=label), text)
        if not match:
            found[key] = None
            continue
        found[key] = re.sub(r"\*+", "", match.group(1)).strip()
    return found


def problems(body, author=""):
    if dependabot(author):
        return []
    got = fields(body)
    bad = []
    for key in ("actor", "critic", "verdict", "musts"):
        value = got[key]
        title = TITLES[key]
        if value is None:
            bad.append(f"missing {title}")
        elif not norm(value):
            bad.append(f"{title} is blank")
    actor = got["actor"]
    critic = got["critic"]
    if actor and critic and norm(actor) and norm(actor) == norm(critic):
        bad.append("Critic is the same as Actor")
    return bad


def emit(message):
    if os.environ.get("GITHUB_ACTIONS"):
        # Annotation text is one line. Newlines would break the command.
        print("::error::" + message.replace("\n", " "))
    else:
        print(message, file=sys.stderr)


FILLED = """\
## Actor-Critic Protocol

- **Actor:** Ada
- **Critic:** Grace
- **Critic verdict / score:** Approve, 9/10
- **All MUSTs fixed:** yes
"""


def self_test():
    cases = [
        ("filled", FILLED, "", []),
        ("slash without spaces", FILLED.replace("verdict / score", "verdict/score"), "", []),
        ("same person, different case", FILLED.replace("Grace", "  ada "), "", ["Critic is the same as Actor"]),
        ("blank template", """\
- **Actor:**
- **Critic:**
- **Critic verdict / score:** <!-- Approve, Approve with fixes, or Reject — n/10 -->
- **All MUSTs fixed:** <!-- yes or no -->
""", "", ["Actor is blank", "Critic is blank", "Critic verdict/score is blank", "All MUSTs fixed is blank"]),
        ("no fields", "Just a summary.\n", "", ["missing Actor", "missing Critic", "missing Critic verdict/score", "missing All MUSTs fixed"]),
        ("empty", "", "", ["missing Actor", "missing Critic", "missing Critic verdict/score", "missing All MUSTs fixed"]),
        ("dependabot empty", "", "dependabot[bot]", []),
        ("dependabot preview", "", "dependabot-preview[bot]", []),
        ("human named dependabot-not", "", "dependabot-not-a-bot", ["missing Actor", "missing Critic", "missing Critic verdict/score", "missing All MUSTs fixed"]),
    ]
    failed = 0
    for name, body, author, want in cases:
        got = problems(body, author)
        if got != want:
            failed += 1
            print(f"self-test {name}: got {got}, want {want}", file=sys.stderr)
    if failed:
        print(f"self-test: {failed} case(s) failed", file=sys.stderr)
        return 1
    print(f"self-test: {len(cases)} cases hold")
    return 0


def main():
    if "--self-test" in sys.argv[1:]:
        return self_test()
    if "PR_BODY" in os.environ:
        body = os.environ["PR_BODY"]
    else:
        body = sys.stdin.read()
    author = os.environ.get("PR_AUTHOR", "")
    bad = problems(body, author)
    if dependabot(author):
        print("Dependabot PR — actor-critic field check skipped")
        return 0
    if bad:
        emit("Actor-critic fields: " + "; ".join(bad))
        return 1
    print("actor-critic fields present; critic differs from actor")
    return 0


if __name__ == "__main__":
    sys.exit(main())
