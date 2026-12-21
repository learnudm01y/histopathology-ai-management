# Publishing changes

Use Git Credential Manager with the owner's browser OAuth session, Python 3 and an HTTPS remote. New clones need this local setup, shared by all linked worktrees.

    git remote set-url origin https://github.com/learnudm01y/histopathology-ai-management.git
    git config --local user.name learnudm01y
    git config --local user.email 201773528+learnudm01y@users.noreply.github.com
    git config --local pair.coauthor "mainpathai <367442542+mainpathai@users.noreply.github.com>"
    git config --local core.hooksPath .githooks

For worktrees on older branches use an absolute path to a trusted copy of the three hook files in the common Git directory. The prepare-commit-msg hook adds the company trailer. The pre-push hook checks the OAuth identity using GitHub's user endpoint and rejects direct updates to main or master. Keep credentials in the credential manager. Do not write them to the repository or server.

## GitHub and production

Use the owner's GitHub OAuth account (learnudm01y) and the mainpathai co-author trailer described in GITHUB_PAIRING.md. Work on a feature branch, open a pull request and merge on GitHub. Deploy only the resulting GitHub main commit verified through the owner's OAuth session. Never upload working tree files or patch production directly. Stop if deployed source has drifted and reconcile it on GitHub first.

Verify the merged SHA against the pull request and origin/main. Fetch it via authenticated Git. For an isolated server, transport the fetched objects using a Git bundle over SSH, verify the reference, and build from that commit. Keep environment files and runtime data on the server. Check for concurrent edits before switching builds and retain a rollback copy. Record the deployed SHA and run health checks.
