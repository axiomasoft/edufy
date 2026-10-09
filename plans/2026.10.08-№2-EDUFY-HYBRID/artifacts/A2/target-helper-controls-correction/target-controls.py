def _target_container(value, container, service, image_config, project, *, created):
    """Validate actual Docker state, independently of the rendered service."""
    require(value['Id'] == container and value['Image'] == service['image'], 'Actual tooling ID/image differs')
    config, host, state = value['Config'], value['HostConfig'], value['State']
    require(config['Image'] == service['image'] and config['Entrypoint'] == ['php']
            and config['Cmd'] == service['command'] and value['Path'] == 'php'
            and value['Args'] == service['command'], 'Actual tooling executable/argv differs')
    require(config['User'] == service['user'] and config['WorkingDir'] == '/app'
            and not config.get('Tty') and not config.get('OpenStdin'), 'Actual tooling user/workdir differs')
    expected_env = dict(item.split('=', 1) for item in image_config['Env'])
    expected_env.update(service['environment'])
    actual_env = config['Env']
    require(len(actual_env) == len(expected_env)
            and dict(item.split('=', 1) for item in actual_env) == expected_env, 'Actual tooling environment differs')
    require(config.get('Healthcheck', {}).get('Test') == ['NONE'], 'Actual tooling healthcheck is executable')
    labels = config.get('Labels', {})
    require(labels.get('com.docker.compose.project') == project
            and labels.get('com.docker.compose.service') == 'tooling'
            and labels.get('com.docker.compose.container-number') == '1'
            and labels.get('net.edufy.purpose') == 'hybrid-a2-tooling', 'Actual tooling ownership differs')
    require(host['NetworkMode'] == 'none' and host['ReadonlyRootfs'] is True
            and not host.get('PortBindings') and not host.get('PublishAllPorts')
            and not host.get('Privileged'), 'Unsafe actual tooling network/rootfs/ports')
    for key in ('CapAdd', 'Devices', 'DeviceRequests', 'DeviceCgroupRules', 'VolumesFrom',
                'Links', 'ExtraHosts', 'GroupAdd', 'SecurityOpt', 'Dns', 'DnsOptions', 'DnsSearch'):
        require(not host.get(key), 'Unsafe actual tooling host option: ' + key)
    require(host.get('PidMode', '') == '' and host.get('IpcMode') == 'private'
            and host.get('UTSMode', '') == '' and host.get('Runtime') == 'runc'
            and host.get('RestartPolicy', {}).get('Name') == 'no'
            and not host.get('AutoRemove') and host.get('Tmpfs') == {'/tmp': 'mode=1777'},
            'Unsafe actual tooling namespaces/restart/tmpfs')
    want = sorted((m['type'], m['source'], m['target'], bool(m.get('read_only'))) for m in service['volumes'])
    got = sorted((m['Type'], m['Source'], m['Destination'], not m['RW']) for m in value['Mounts'])
    require(got == want and all(m.get('Propagation') == 'rprivate' for m in value['Mounts']),
            'Actual tooling mounts differ')
    require(set(value['NetworkSettings']['Networks']) == {'none'}
            and not any(value['NetworkSettings'].get('Ports', {}).values()), 'Actual tooling published network differs')
    require(not state['Running'] and not state['Paused'] and not state['Restarting']
            and not state['Dead'] and state['Pid'] == 0, 'Unexpected actual tooling state')
    if created:
        require(state['Status'] == 'created' and state['StartedAt'] == '0001-01-01T00:00:00Z'
                and state['ExitCode'] == 0, 'Tooling executed before validation')
    else:
        require(state['Status'] == 'exited' and isinstance(state['ExitCode'], int)
                and not state.get('Error') and not state['OOMKilled'], 'Tooling did not finish normally')


def target_php(command, writable_root, extra_env=None, *, readonly_inputs=()):
    """Create, authenticate, execute and remove one bounded pinned PHP container."""
    require(isinstance(command, list) and command and all(isinstance(arg, str) for arg in command), 'PHP argv list required')
    extra_env = {} if extra_env is None else extra_env
    require(isinstance(extra_env, dict) and all(isinstance(k, str) and isinstance(v, str) for k, v in extra_env.items()),
            'String environment required')
    require(set(extra_env) <= {'APP_RUNTIME', 'APP_PROCESS'}, 'Unadmitted tooling environment')
    output = local(writable_root)
    require(output.is_dir() and output.is_relative_to(ROOT / 'storage/hybrid')
            and len(output.relative_to(ROOT / 'storage/hybrid').parts) >= 1, 'Target tooling needs a bounded task output')
    file_inventory(output)
    readonly = [local(path) for path in readonly_inputs]
    require(len(set(readonly)) == len(readonly), 'Duplicate readonly tooling input')
    for path in readonly:
        require(path != output and path.is_relative_to(output) and (path.is_file() or path.is_dir()),
                'Readonly tooling input must be regular and inside owned output')
        require(not any(path != other and (path.is_relative_to(other) or other.is_relative_to(path)) for other in readonly),
                'Overlapping readonly tooling inputs')
        if path.is_dir(): file_inventory(path)
    recipe = local('docker/compose.hybrid-tooling.yaml')
    require(digest(recipe.read_bytes()) == '9d6158f06ecec25b34597135257bed2e1f3e0ba90f4b4725796e8d443ec25866',
            'Fixed tooling recipe differs')
    control = local('storage/hybrid/a2-tooling', exists=False)
    control.mkdir(parents=True, exist_ok=True)
    require(not output.is_relative_to(control) and not control.is_relative_to(output), 'Tooling output/control overlap')
    invocation = control / ('invocation-' + uuid.uuid4().hex[:12])
    invocation.mkdir()
    for name in ('composer-home', 'composer-cache'): (invocation / name).mkdir()
    target_path = lambda p: '/app/' + local(p).relative_to(ROOT).as_posix()
    translate = lambda arg: '/app' if arg == str(ROOT) else arg.replace(str(ROOT) + '/', '/app/')
    argv = [translate(arg) for arg in command]
    project = 'edufy_hybrid_a2_' + invocation.name.replace('-', '_')
    image = 'sha256:6313fdf8e8192e71364a2f61ead32ae8cc4e16f586d55e2b8ff7c327ddb346ad'
    service = {'image': image, 'pull_policy': 'never', 'network_mode': 'none',
        'user': str(os.getuid()) + ':' + str(os.getgid()), 'working_dir': '/app', 'read_only': True,
        'entrypoint': ['php'], 'command': argv, 'healthcheck': {'disable': True},
        'labels': {'net.edufy.purpose': 'hybrid-a2-tooling'},
        'environment': {'APP_ENV': 'testing', 'COMPOSER_DISABLE_NETWORK': '1',
            'COMPOSER_HOME': '/app/storage/hybrid/a2-tooling/composer-home',
            'COMPOSER_CACHE_DIR': '/app/storage/hybrid/a2-tooling/composer-cache',
            **{key: translate(value) for key, value in extra_env.items()}},
        'volumes': [{'type': 'bind', 'source': str(ROOT), 'target': '/app', 'read_only': True},
            {'type': 'bind', 'source': str(invocation), 'target': '/app/storage/hybrid/a2-tooling', 'read_only': True},
            {'type': 'bind', 'source': str(invocation / 'composer-home'), 'target': '/app/storage/hybrid/a2-tooling/composer-home'},
            {'type': 'bind', 'source': str(invocation / 'composer-cache'), 'target': '/app/storage/hybrid/a2-tooling/composer-cache'},
            {'type': 'bind', 'source': str(output), 'target': target_path(output)}]
            + [{'type': 'bind', 'source': str(path), 'target': target_path(path), 'read_only': True} for path in readonly],
        'tmpfs': ['/tmp:mode=1777']}
    expected = {'name': project, 'services': {'tooling': service}}
    # A self-contained authenticated contract avoids re-reading a mutable recipe at create/down.
    literal = json.loads(json.dumps(expected).replace('$', '$$'))
    write_json(invocation / 'compose.json', literal)
    env = {key: value for key, value in os.environ.items() if key in {'PATH', 'HOME', 'DOCKER_HOST', 'DOCKER_CONTEXT', 'DOCKER_CONFIG', 'XDG_RUNTIME_DIR'}}
    compose = ['docker', 'compose', '--env-file', '/dev/null', '-p', project, '-f', str(invocation / 'compose.json')]
    commands = []
    def run(args, *, check=False):
        result = subprocess.run(args, env=env, text=True, capture_output=True)
        commands.append({'argv': args, 'exit': result.returncode, 'stdout_sha256': digest(result.stdout.encode()),
                         'stderr_sha256': digest(result.stderr.encode())})
        write_json(invocation / 'commands.json', commands)
        if check: require(result.returncode == 0, 'Target tooling command failed: ' + result.stderr[-1000:])
        return result
    def owned_id():
        value = run(compose + ['ps', '-a', '-q', 'tooling'], check=True).stdout.strip()
        require(not value or re.fullmatch('[0-9a-f]{64}', value), 'Expected exactly one owned tooling container')
        return value
    def inspect(container, name):
        value = run(['docker', 'inspect', container], check=True)
        (invocation / name).write_text(value.stdout)
        values = json.loads(value.stdout)
        require(len(values) == 1, 'Expected exactly one actual tooling inspection')
        return values[0]
    container = None
    create_attempted = False
    try:
        rendered = run(compose + ['config', '--format', 'json', '--no-interpolate'], check=True)
        (invocation / 'rendered-config.json').write_text(rendered.stdout)
        require(json.loads(rendered.stdout) == literal, 'Rendered tooling contract differs')
        image_result = run(['docker', 'image', 'inspect', image], check=True)
        (invocation / 'image-inspect.json').write_text(image_result.stdout)
        images = json.loads(image_result.stdout)
        require(len(images) == 1 and images[0]['Id'] == image, 'Pinned tooling image differs')
        require(not owned_id(), 'Tooling project is not fresh')
        create_attempted = True
        made = run(compose + ['create', '--no-build', '--pull', 'never', 'tooling'])
        container = owned_id()
        require(made.returncode == 0 and container, 'Target tooling create failed')
        before = inspect(container, 'before-inspect.json')
        _target_container(before, container, service, images[0]['Config'], project, created=True)
        run(['docker', 'start', '--attach', container])
        after = inspect(container, 'after-inspect.json')
        _target_container(after, container, service, images[0]['Config'], project, created=False)
        require(before['Config'] == after['Config'] and before['Mounts'] == after['Mounts'], 'Tooling configuration changed during execution')
        logs = run(['docker', 'logs', container], check=True)
        (invocation / 'output.log').write_text(logs.stdout + logs.stderr)
        write_json(invocation / 'execution.json', {'container': container, 'exit': after['State']['ExitCode'], 'pre_start_validated': True})
        return subprocess.CompletedProcess(compose, after['State']['ExitCode'], logs.stdout, logs.stderr)
    finally:
        if create_attempted:
            # Creation can fail after making a container; discover only this exact project.
            try:
                if not container: container = owned_id()
            finally:
                # Even an ID lookup failure must not skip this owned project cleanup.
                cleanup = run(compose + ['down'])
                (invocation / 'cleanup.log').write_text(cleanup.stdout + cleanup.stderr)
                if container:
                    absent = run(['docker', 'inspect', container])
                    if absent.returncode == 0:
                        run(['docker', 'rm', '--force', container], check=True)
                        absent = run(['docker', 'inspect', container])
                    (invocation / 'absence.log').write_text(absent.stdout + absent.stderr)
                    require(absent.returncode != 0 and ('no such object: ' + container) in absent.stderr.lower(),
                            'Exact tooling container cleanup absence unproven')
                require(not owned_id(), 'Owned tooling project cleanup incomplete')
                write_json(invocation / 'cleanup.json', {'container': container, 'absent': True, 'compose_down_exit': cleanup.returncode})
                require(cleanup.returncode == 0, 'Target tooling cleanup failed; inspect ' + str(invocation))
