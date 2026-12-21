#!/usr/bin/python3
"""Check access before advertising this worker. Never log key material or model data."""
import json
import os
from pathlib import Path
import urllib.request

marker = Path('/run/histo-gemini/ready')
marker.unlink(missing_ok=True)
key = os.environ.get('GEMINI_API_KEY', '')
model = os.environ.get('V4_GEMINI_MODEL', 'gemini-3.1-pro-preview')
ready = False
if key and os.access('/usr/local/bin/gemini', os.X_OK):
    try:
        request = urllib.request.Request(
            'https://generativelanguage.googleapis.com/v1beta/models/' + model,
            headers={'x-goog-api-key': key})
        with urllib.request.urlopen(request, timeout=10) as response:
            ready = 'generateContent' in json.load(response)['supportedGenerationMethods']
    except (OSError, KeyError, ValueError):
        print('Gemini authentication or model access check failed.', flush=True)

if ready:
    marker.touch()
# Reload credentials regularly, only between jobs. An unconfigured worker stays idle.
if not ready:
    import time
    time.sleep(45)
else:
    os.execv('/usr/bin/php', ['php', 'artisan', 'queue:work', 'database_long', '--queue=v4',
             '--timeout=7200', '--tries=1', '--memory=2048', '--sleep=5', '--max-time=600'])
