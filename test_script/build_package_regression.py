"""Exercise packaging in an isolated tree, including rejected release requests."""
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
                 'includes/class-cm-fido-build.php', 'assets/leaflet/leaflet.js', 'assets/admin-navigation.css',
                 'docs/Anything_Goes_BBS_JS8_Console_Command_Reference.docx'):
        (root / name).parent.mkdir(parents=True, exist_ok=True)
        shutil.copyfile(source / name, root / name)
    plugin = root / 'anything-goes-bbs.php'
    readme = root / 'readme.txt'
    version = re.search(r'\* Version:\s+([\d.]+)', plugin.read_text()).group(1)
    archive = root / 'dist' / f'anything-goes-bbs-{version}.zip'

    def package(*args, reject=False):
        result = subprocess.run(['bash', 'scripts/build-plugin.sh', *args], cwd=root,
                                capture_output=True, text=True)
        if reject:
            assert result.returncode and 'Release version mismatch' in result.stderr, result
            assert archive.read_bytes() == original
            return
        assert result.returncode == 0, result.stderr
        path = Path(result.stdout.splitlines()[0].split(': ', 1)[1])
        with zipfile.ZipFile(path) as z:
            assert z.testzip() is None
            return json.loads(z.read('anything-goes-bbs/build-info.json'))

    for args in (['init', '-q'], ['add', '.'], ['-c','user.name=Fixture', '-c','user.email=fixture@example.invalid',
                                               'commit','--no-gpg-sign','-qm','Build fixture']):
        subprocess.run(['git', *args], cwd=root, check=True)
    dev = package()
    assert dev['channel'] == 'development'
    with (root / 'assets/admin-navigation.css').open('a') as f:
        f.write('/* changed */')
    dirty = package()
    assert dirty['revision'] == dev['revision'] + '-dirty'
    assert dev['id'] != dirty['id']
    print('PASS: Changed CSS produces a new development package fingerprint')
    assert package('-release', version)['channel'] == 'release'
    original = archive.read_bytes()
    # Exercise the packaged path without replacing the disposable site's plugin.
    with zipfile.ZipFile(archive) as z:
        z.extractall(root / 'installed')
    check = r'''
define('ABSPATH', __DIR__);
define('CM_FIDO_DIR', __DIR__ . '/');
define('CM_FIDO_URL', 'https://fixture.invalid/bbs/');
define('CM_FIDO_VERSION', $argv[1]);
function set_url_scheme($url, $scheme) { return $url; }
function add_query_arg($key, $value, $url) { return $url.'?'.$key.'='.$value; }
require 'includes/class-cm-fido-build.php';
$label = CM_FIDO_Build::display();
unlink('build-info.json');
echo json_encode([$label, CM_FIDO_Build::assetUrl(CM_FIDO_URL.'assets/admin-navigation.css')]);
'''
    installed = root / 'installed' / 'anything-goes-bbs'
    label, url = json.loads(subprocess.check_output(['php', '-r', check, version], cwd=installed))
    assert label == f"{version} release {dirty['revision']} / {dirty['id'][:12]}"
    assert url.endswith(f"?ver={version}-{dirty['revision']}-{dirty['id'][:16]}")
    print('PASS: Running build retains startup identity and package asset key')
    wrong = version + '1'
    package('--release', wrong, reject=True)
    for file, marker in [(plugin, '* Version:'), (plugin, "define('CM_FIDO_VERSION'"), (readme, 'Stable tag:')]:
        text = file.read_text()
        lines = text.splitlines(keepends=True)
        file.write_text(''.join(line.replace(version, wrong) if marker in line else line for line in lines))
        package('-release', version, reject=True)
        file.write_text(text)
        print('PASS: Refused mismatched', marker)
    readme.write_text('No declared stable version\n')
    package('-release', version, reject=True)
    print('PASS: Missing stable tag rejected and existing ZIP unchanged')
