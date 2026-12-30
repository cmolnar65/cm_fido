"""Install the actual package ZIP into isolated disposable WordPress sites."""
import os
import json
import re
import shutil
import subprocess
import tarfile
import tempfile
import zipfile
from io import BytesIO
from pathlib import Path
from secrets import token_hex

source = Path(__file__).resolve().parents[1]
wp_source = Path(os.environ.get('CM_FIDO_TEST_WP_ROOT', '')).resolve()
lab = Path('/workspace/.fbb-lab').resolve()
if not wp_source.is_relative_to(lab) or not (wp_source / 'wp-load.php').is_file():
    raise SystemExit('CM_FIDO_TEST_WP_ROOT must be the disposable /workspace/.fbb-lab WordPress site')
config_source = (wp_source / 'wp-config.php').read_text()
if str(lab / 'db.sock') not in config_source:
    raise SystemExit('Disposable WordPress must use the .fbb-lab MariaDB socket')
if not re.search(r"\$table_prefix\s*=\s*['\"][^'\"]+['\"]\s*;", config_source):
    raise SystemExit('Cannot isolate WordPress table prefix')

def run(*args, cwd=None):
    result = subprocess.run(args, cwd=cwd, text=True, capture_output=True)
    if result.returncode:
        raise RuntimeError(f'{args[0]} failed ({result.returncode}): {result.stderr[-1200:]}')
    return result.stdout

def install_zip(archive, wp):
    plugins = wp / 'wp-content/plugins'
    installed = plugins / 'anything-goes-bbs'
    if installed.is_symlink():
        installed.unlink()
    elif installed.exists():
        shutil.rmtree(installed)
    with zipfile.ZipFile(archive) as z:
        assert z.testzip() is None
        if any(not name.startswith('anything-goes-bbs/') or '..' in Path(name).parts for name in z.namelist()):
            raise RuntimeError('Unexpected package archive path')
        z.extractall(plugins)
    assert (installed / 'anything-goes-bbs.php').is_file()

def fixture(stage, wp, prefix, revision):
    return run('php', str(wp / 'test_script/fixtures/package_install.php'), stage, prefix, revision, cwd=wp).strip()

with tempfile.TemporaryDirectory(prefix='cm-fido-package-install-') as tmp:
    base = Path(tmp)
    # Build the candidate from the current source, including work awaiting a checkpoint.
    candidate_output = run('bash', 'scripts/build-plugin.sh', cwd=source)
    candidate = Path(candidate_output.splitlines()[0].split(': ', 1)[1])
    assert candidate.is_file()
    with zipfile.ZipFile(candidate) as z:
        revision = json.loads(z.read('anything-goes-bbs/build-info.json'))['revision']
    previous_root = base / 'previous'
    previous_root.mkdir()
    archive_bytes = subprocess.check_output(['git', 'archive', '--format=tar', 'refs/tags/0.5.8'], cwd=source)
    with tarfile.open(fileobj=BytesIO(archive_bytes)) as archive:
        archive.extractall(previous_root, filter='data')
    run('git', 'init', '-q', cwd=previous_root)
    run('git', 'add', '.', cwd=previous_root)
    run('git', '-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
        'commit', '--no-gpg-sign', '-qm', 'Previous release fixture', cwd=previous_root)
    previous_output = run('bash', 'scripts/build-plugin.sh', '-release', '0.5.8', cwd=previous_root)
    previous = Path(previous_output.splitlines()[0].split(': ', 1)[1])
    for role in ('fresh', 'upgrade'):
        wp = base / role
        shutil.copytree(wp_source, wp, symlinks=True)
        prefix = f'cmfido_it_{token_hex(6)}_'
        config = re.sub(r"\$table_prefix\s*=\s*['\"][^'\"]+['\"]\s*;",
                        f"$table_prefix = '{prefix}';", config_source, count=1)
        (wp / 'wp-config.php').write_text(config)
        test_fixture = wp / 'test_script/fixtures/package_install.php'
        test_fixture.parent.mkdir(parents=True)
        shutil.copyfile(source / 'test_script/fixtures/package_install.php', test_fixture)
        try:
            install_zip(candidate if role == 'fresh' else previous, wp)
            print(fixture('fresh' if role == 'fresh' else 'upgrade_before', wp, prefix, revision))
            if role == 'upgrade':
                install_zip(candidate, wp)
                print(fixture('upgrade_after', wp, prefix, revision))
            print(fixture('reload', wp, prefix, revision))
            lobby = fixture('fleet_lobby', wp, prefix, revision)
            assert '<h1>Signal Fleet</h1>' in lobby
            assert '/anything-goes-bbs/doors/signal-fleet/cm-fido-fleet.css' in lobby
            print('PASS: installed Signal Fleet lobby and stylesheet')
        finally:
            print(fixture('cleanup', wp, prefix, revision))
