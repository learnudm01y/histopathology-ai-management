#!/usr/bin/python3
"""One request per local socket. OAuth and model execution stay under histo-agy."""
import json
import os
from pathlib import Path
import re
import subprocess
import sys
import tempfile

HOME = Path('/var/lib/histo-agy')
ROOT = Path('/var/www/html/histopathology-ai-management/storage/app/v2_diagnose')
CLI = '/usr/local/bin/agy'
POLICY = {'agentMode': '', 'allowNonWorkspaceAccess': False, 'useG1Credits': False,
          'permissions': {'deny': ['command(*)', 'mcp(*)', 'read_url(*)', 'execute_url(*)',
                                   'write_file(*)', 'read_file(/var/lib)', 'read_file(/proc)',
                                   'read_file(/etc)', 'read_file(/tmp)', 'read_file(/usr)']}}


def send(**msg):
    print(json.dumps(msg), flush=True)


def models():
    def query(args, timeout):
        return subprocess.run([CLI, *args], stdin=subprocess.DEVNULL, capture_output=True,
                              timeout=timeout, check=True, text=True).stdout
    query(['login', '--status'], 5)
    output = re.sub(r'\x1b\[[0-9;?]*[A-Za-z]', '', query(['models'], 12))
    return list(dict.fromkeys(re.findall(r'\bgemini-[a-z0-9][a-z0-9.-]{0,79}\b', output.lower())))


def inputs(path):
    patterns = (['overview.jpg', 'manifest.json', 'density.json', 'sheets/sheet_*.jpg',
                 'view/P*.jpg', 'zoom/P*.jpg'] if path.parent == ROOT else ['site_*.jpg'])
    for pattern in patterns:
        for p in path.glob(pattern):
            if p.resolve() == p and p.is_file() and re.fullmatch(r'[\w./-]+', str(p)):
                yield str(p.relative_to(path))


def args_for(path, paths, model, timeout, resume):
    cmd = ['/usr/bin/bwrap', '--die-with-parent', '--unshare-pid', '--new-session',
           '--ro-bind', '/usr', '/usr', '--symlink', 'usr/bin', '/bin',
           '--symlink', 'usr/lib', '/lib', '--symlink', 'usr/lib64', '/lib64',
           '--proc', '/proc', '--dev', '/dev', '--tmpfs', '/tmp']
    for item in ('ssl', 'hosts', 'resolv.conf', 'passwd', 'nsswitch.conf'):
        cmd.extend(['--ro-bind', '/etc/' + item, '/etc/' + item])
    cmd += ['--bind', str(HOME), str(HOME), '--dir', '/workspace']
    for name in paths:
        cmd.extend(['--ro-bind', str(path / name), '/workspace/' + name])
    cmd += ['--chdir', '/workspace', CLI, '--no-server', '--disable-slash-commands',
            '--settings', json.dumps(POLICY), '--input-format', 'stream-json',
            '--output-format', 'stream-json', '--print-timeout', str(timeout) + 's',
            '--model', model]
    if resume:
        cmd += ['--conversation', resume]
    return cmd


def observe(event, paths, seen):
    step = event.get('step_update') or {}
    info = step.get('tool_info') or {}
    if (step.get('state') == 'DONE' and not info.get('error')
            and (info.get('name') or step.get('tool_name')) in ('view_file', 'read_file')):
        params = info.get('parameters') or {}
        if isinstance(params, str):
            params = json.loads(params)
        name = (params.get('AbsolutePath') or params.get('Path') or '').removeprefix('/workspace/')
        if name in paths and name not in seen:
            send(read=name)
            seen.add(name)
    return event.get('result') if event.get('event') == 'result' else None


def run(req, choices):
    run_id = req['run']
    if not re.fullmatch(r'[1-9]\d{0,17}(/(typecheck|benigncheck)/r[1-9]\d?)?', run_id):
        raise ValueError()
    path = ROOT / run_id
    if path.resolve() != path or not path.is_dir():
        raise ValueError()
    model = req.get('model')
    if not model or model == 'default':
        model = choices[0]
    if model not in choices:
        raise ValueError()
    previous = req.get('resume')
    marker = HOME / ('session-' + run_id.replace('/', '-'))
    if previous and (not marker.is_file() or marker.read_text() != previous + ':' + model):
        raise ValueError()
    paths = set(inputs(path))
    if not any(s.endswith('.jpg') for s in paths):
        raise ValueError()
    timeout = max(10, min(int(req['timeout']), 5400))
    cmd = args_for(path, sorted(paths), model, timeout, previous)
    result = None
    seen = set()
    with tempfile.TemporaryFile() as source:
        source.write((json.dumps({'event': 'user', 'message': {'content': req['prompt']}}) + '\n').encode())
        source.seek(0)
        with subprocess.Popen(['/usr/bin/timeout', '-k', '5', str(timeout + 10), *cmd],
                              stdin=source, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL) as proc:
            try:
                for line in proc.stdout:
                    if line.startswith(b'{'):
                        result = observe(json.loads(line), paths, seen) or result
                if proc.wait() or not result or result['status'] != 'SUCCESS':
                    raise ValueError()
            finally:
                if proc.poll() is None:
                    proc.kill()
    sid = result['conversation_id']
    if not re.fullmatch(r'[\da-fA-F-]{36}', sid):
        raise ValueError()
    marker.write_text(sid + ':' + model)
    send(ok=True, model=model, session=sid, answer=result['response'], usage=result.get('usage', {}),
         duration=result.get('duration_seconds', 0), turns=result.get('num_turns', 1))


def main():
    os.umask(0o077)
    try:
        req = json.loads(sys.stdin.buffer.readline(2 * 1024 * 1024))
        choices = models()
        if req['action'] == 'status':
            send(ok=bool(choices), models=choices)
        elif req['action'] == 'read' and choices:
            run(req, choices)
        else:
            send(ok=False)
    except Exception as exc:
        send(ok=False, reason=type(exc).__name__)


if __name__ == '__main__':
    main()
