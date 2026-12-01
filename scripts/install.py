#!/usr/bin/env python3
"""Install Atlas ERP's local MySQL and API services with Docker Compose."""

import argparse
import base64
import json
import os
from pathlib import Path
import secrets
import shutil
import subprocess
import sys
import tempfile

ROOT = Path(__file__).resolve().parents[1]
PROFILES = json.loads((ROOT / 'backend/resources/erp/profiles.json').read_text(encoding='utf-8'))
SETTINGS = {
    'APP_KEY', 'ERP_WORKSPACE_KEY', 'ATLAS_DB_PASSWORD', 'ATLAS_DB_ROOT_PASSWORD',
    'ERP_WORKSPACE_NAME', 'ERP_INDUSTRY_PROFILE', 'ATLAS_API_PORT',
}


def workspace_name(value):
    name = value.strip()
    if not name or len(name) > 80 or any(not char.isprintable() for char in name):
        raise ValueError('Enter a workspace name of up to 80 printable characters.')
    return name


def port_number(value):
    port = int(value)
    if not 1024 <= port <= 65535:
        raise ValueError('Choose a port from 1024 to 65535.')
    return port


def prompt(label, default, parse):
    while True:
        value = input(f'{label} [{default}]: ').strip() or default
        try:
            return parse(value)
        except ValueError as error:
            print(error)


def choose_profile(value):
    if value not in PROFILES:
        raise ValueError('Enter one of the displayed industry profile codes.')
    return value


def write_environment(path, profile, name, port):
    # Compose treats single-quoted values literally, apart from escaped apostrophes.
    project_name = name.replace("'", "\\'")
    content = '\n'.join([
        'APP_KEY=base64:' + base64.b64encode(secrets.token_bytes(32)).decode('ascii'),
        'ERP_WORKSPACE_KEY=' + secrets.token_hex(32),
        'ATLAS_DB_PASSWORD=' + secrets.token_hex(32),
        'ATLAS_DB_ROOT_PASSWORD=' + secrets.token_hex(32),
        f"ERP_WORKSPACE_NAME='{project_name}'",
        f'ERP_INDUSTRY_PROFILE={profile}',
        f'ATLAS_API_PORT={port}',
        '',
    ])
    # Publish a complete 0600 file and preserve any existing file, even with concurrent installers.
    with tempfile.NamedTemporaryFile(mode='w', encoding='utf-8', dir=path.parent) as temporary:
        temporary.write(content)
        temporary.flush()
        os.link(temporary.name, path)


class ComposeInstaller:
    def __init__(self, environment_file):
        self.environment_file = environment_file
        self.environment = {
            key: value for key, value in os.environ.items() if key not in SETTINGS
        }

    def run(self, *args, capture=False):
        return subprocess.run(
            ['docker', 'compose', '--env-file', str(self.environment_file), *args],
            cwd=ROOT,
            env=self.environment,
            check=True,
            capture_output=capture,
            text=True,
        )

    def check_tools(self):
        subprocess.run(['docker', 'compose', 'version'], cwd=ROOT, check=True)
        subprocess.run(
            ['docker', 'info', '--format', '{{.ServerVersion}}'],
            cwd=ROOT,
            check=True,
        )

    def install(self):
        self.run('up', '-d', '--build', '--wait', '--wait-timeout', '180')
        self.run('exec', '-T', 'api', 'php', '-r', """
            $headers = ['Authorization: Bearer '.getenv('ERP_WORKSPACE_KEY'), 'Accept: application/json'];
            $context = stream_context_create(['http' => ['header' => $headers, 'timeout' => 10]]);
            foreach (['workspace', 'documents'] as $route) {
                $body = @file_get_contents('http://127.0.0.1/api/'.$route, false, $context);
                if ($body === false) {
                    fwrite(STDERR, "Atlas API readiness failed for {$route}.\n");
                    exit(1);
                }
                $data = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
                if ($route === 'workspace') {
                    $workspace = $data;
                } elseif (!isset($data['data'], $workspace['name'], $workspace['profile']['label'])) {
                    fwrite(STDERR, "Atlas API returned an unexpected readiness response.\n");
                    exit(1);
                }
            }
            echo "Workspace verified: ".$workspace['name']." (".$workspace['profile']['label'].")\n";
        """)
        port = self.run('port', 'api', '80', capture=True).stdout.strip().rsplit(':', 1)[-1]
        return int(port)

    def launch_web(self, port):
        subprocess.run([
            'flutter', 'run', '-d', 'web-server', '--web-hostname', 'localhost',
            '--web-port', '5173', f'--dart-define=ERP_API_URL=http://localhost:{port}',
        ], cwd=ROOT / 'frontend', check=True)


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument('--profile', choices=PROFILES, help='Select an industry profile')
    parser.add_argument('--workspace', help='Name shown in the workspace')
    parser.add_argument('--port', type=port_number, help='Local API port, default 3001')
    parser.add_argument('--env-file', type=Path, default=ROOT / '.env')
    parser.add_argument('--web', action='store_true', help='Start the Flutter web workspace after installation')
    parser.add_argument('--yes', action='store_true', help='Use defaults without prompting')
    options = parser.parse_args()
    path = options.env_file.absolute()

    if path.exists() or path.is_symlink():
        if any(value is not None for value in (options.profile, options.workspace, options.port)):
            parser.error('The environment file already exists. Rerun without profile, workspace, or port options, or edit the file directly.')
        print(f'Using the existing environment file at {path}', flush=True)
    else:
        installer = ComposeInstaller(path)
        installer.check_tools()
        if not options.yes and options.profile is None:
            print('Choose an industry profile. All modules remain available.')
            for key, profile in PROFILES.items():
                print(f"  {key:<15} {profile['label']}")
        profile = options.profile or ('all' if options.yes else prompt('Industry profile', 'all', choose_profile))
        name = (workspace_name(options.workspace) if options.workspace is not None
                else ('Atlas ERP' if options.yes else prompt('Workspace name', 'Atlas ERP', workspace_name)))
        port = options.port or (3001 if options.yes else prompt('Local API port', '3001', port_number))
        write_environment(path, profile, name, port)
        print(f'Created a private environment file at {path}', flush=True)

    installer = ComposeInstaller(path)
    port = installer.install()
    print(f'Atlas API: http://localhost:{port}', flush=True)
    print(f'The workspace key is stored in {path}.', flush=True)
    if options.web:
        if shutil.which('flutter') is None:
            raise ValueError('The API is ready. Install Flutter 3.44.0, then rerun with --web to start the browser workspace.')
        print('The browser workspace will run at http://localhost:5173.', flush=True)
        installer.launch_web(port)
    else:
        print('To launch the browser workspace, install Flutter 3.44.0 and rerun the installer with --web.')

    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except (OSError, ValueError, subprocess.CalledProcessError) as error:
        print(f'Installation stopped. {error}', file=sys.stderr)
        sys.exit(1)
    except (EOFError, KeyboardInterrupt):
        print('\nInstallation cancelled. Rerun the installer to continue.', file=sys.stderr)
        sys.exit(130)
