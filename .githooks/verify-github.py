"""Validate the account selected by Git Credential Manager before a GitHub push."""
import json
import os
import ssl
import subprocess
import sys
import urllib.request


def check():
    url = sys.argv[1]
    if url not in ("https://github.com/learnudm01y/histopathology-ai-management", "https://github.com/learnudm01y/histopathology-ai-management.git"):
        raise ValueError("unexpected remote")
    record = subprocess.run(
        ["git", "-c", "credential.interactive=false", "credential", "fill"],
        input="url=" + url + "\n\n", text=True, capture_output=True, check=True,
        env=dict(os.environ, GIT_TERMINAL_PROMPT="0", GCM_INTERACTIVE="never"),
    ).stdout
    token = dict(line.split("=", 1) for line in record.splitlines() if "=" in line).get("password", "")
    if not token.startswith("gho_"):
        raise ValueError("OAuth login required")
    try:
        import certifi
        context = ssl.create_default_context(cafile=certifi.where())
    except ImportError:
        context = ssl.create_default_context()
    request = urllib.request.Request("https://api.github.com/user", headers={
        "Authorization": "Bearer " + token, "User-Agent": "project-push-check",
    })
    with urllib.request.urlopen(request, context=context, timeout=20) as response:
        user = json.load(response)
    if user["login"] != "learnudm01y":
        raise ValueError("unexpected GitHub account")
    print("GitHub OAuth verified for " + user["login"])


if __name__ == "__main__":
    try:
        check()
    except Exception:
        sys.exit("Push stopped. Check the HTTPS origin, network, and learnudm01y GitHub OAuth login.")
