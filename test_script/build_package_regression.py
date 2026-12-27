"""Exercise development and release packaging in an isolated Git repository."""
import json
import re
import shutil
import subprocess
import tempfile
import zipfile
from pathlib import Path

source = Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as tmp:
    root = Path(tmp)
    for name in ('anything-goes-bbs.php', 'readme.txt', 'scripts/build-plugin.sh',
                 'scripts/fido-worker-update-restart.sh', 'assets/leaflet/LICENSE.txt',
                 'includes/class-cm-fido-build.php', 'assets/leaflet/leaflet.js',
                 'assets/admin-navigation.css',
                 'docs/Anything_Goes_BBS_JS8_Console_Command_Reference.docx'):
        (root / name).parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(source / name, root / name)
    (root / 'docs/INSTALL.md').write_text('# Install\n')
    (root / 'README.md').write_text('[Install](docs/INSTALL.md#setup)\n')
    (root / '.gitignore').write_text('dist/\nincludes/ignored.php\n')
    plugin = root / 'anything-goes-bbs.php'
    version = re.search(r'\* Version:\s+([\d.]+)', plugin.read_text()).group(1)
    release_archive = root / 'dist' / f'anything-goes-bbs-{version}.zip'

    def git(*args):
        return subprocess.check_output(['git', *args], cwd=root, text=True).strip()

    def package(*args, reject=False):
        result = subprocess.run(['bash', 'scripts/build-plugin.sh', *args], cwd=root,
                                capture_output=True, text=True)
        if reject:
            assert result.returncode and ('Error:' in result.stderr or
                                          'Release version mismatch' in result.stderr), result
            return None
        assert result.returncode == 0, result.stderr
        path = Path(result.stdout.splitlines()[0].split(': ', 1)[1])
        with zipfile.ZipFile(path) as z:
            assert z.testzip() is None
            return path, json.loads(z.read('anything-goes-bbs/build-info.json'))

    git('init', '-q')
    git('add', '.')
    git('-c', 'user.name=Fixture', '-c', 'user.email=fixture@example.invalid',
        'commit', '--no-gpg-sign', '-qm', 'Build fixture')
    commit = git('rev-parse', 'HEAD')
    _, dev = package()
    assert dev['revision'] == commit[:12]
    (root / 'includes/ignored.php').write_text('<?php // ignored\n')
    (root / 'includes/untracked.php').write_text('<?php // untracked\n')
    dirty_path, dirty = package()
    assert dirty['revision'] == commit[:12] + '-dirty'
    with zipfile.ZipFile(dirty_path) as z:
        assert 'anything-goes-bbs/includes/untracked.php' in z.namelist()
    package('-release', version, reject=True)
    (root / 'includes/untracked.php').unlink()
    css = root / 'assets/admin-navigation.css'
    pristine = css.read_text()
    css.write_text(pristine + '/* tracked change */\n')
    package('-release', version, reject=True)
    git('add', str(css.relative_to(root)))
    package('-release', version, reject=True)
    css.write_text(pristine)
    git('restore', '--staged', str(css.relative_to(root)))
    assert git('status', '--porcelain') == ''
    release_path, release = package('-release', version)
    assert release['channel'] == 'release' and release['revision'] == commit[:12]
    original = release_path.read_bytes()
    with zipfile.ZipFile(release_path) as z:
        names = z.namelist()
        assert 'anything-goes-bbs/includes/ignored.php' not in names
        assert 'anything-goes-bbs/docs/INSTALL.md' not in names
        assert 'anything-goes-bbs/scripts/build-plugin.sh' not in names
        readme = z.read('anything-goes-bbs/README.md').decode()
        assert f'https://github.com/cmolnar65/cm_fido/blob/{commit}/docs/INSTALL.md#setup' in readme
        assert z.read('anything-goes-bbs/assets/admin-navigation.css') == pristine.encode()
    assert (root / 'README.md').read_text() == '[Install](docs/INSTALL.md#setup)\n'
    css.write_text(pristine + '/* after release */\n')
    package('-release', version, reject=True)
    assert release_path.read_bytes() == original
    css.write_text(pristine)
    package('--release', version + '1', reject=True)
    assert release_path.read_bytes() == original
    source_links = re.findall(r'\]\((docs/[^)#]+)', (source / 'README.md').read_text())
    assert source_links and all((source / link).is_file() for link in source_links)
    print('PASS: clean and dirty builds, release safeguards, README links and archive preservation')
