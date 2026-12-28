import { describe, expect, it } from 'vitest';
import { settingPlace } from './setting-link';

describe('settingPlace', () => {
    it.each([
        ['services.svc_a.deploy.startCommand', 'deploy', 'start-command'],
        ['services.svc_a.deploy.healthcheck', 'deploy', 'health-check'],
        ['services.svc_a.deploy.files', 'advanced', 'config-files'],
        ['services.svc_a.build.dockerfilePath', 'build', 'dockerfile'],
        ['services.svc_a.build.buildCommand', 'build', 'build-command'],
        ['services.svc_a.scaling.memoryMb', 'scaling', 'memory'],
        ['services.svc_a.source', 'source', 'image'],
        ['services.svc_a.variables.var_b', 'variables', null],
        ['connections.con_a', 'variables', null],
    ])('%s is on %s', (path, page, focus) => {
        expect(settingPlace(path)).toEqual({ page, focus });
    });
});
