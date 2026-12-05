import { describe, expect, it } from 'vite-plus/test';
import { needsHostKeyCheck, usesSsh } from './git-connection-card';

const connection = (
    over: Partial<App.Data.Git.GitConnectionData>,
): App.Data.Git.GitConnectionData =>
    ({
        id: 'gcn_1',
        provider: 'git',
        url: 'https://github.com/heroku/node-js-getting-started.git',
        status: 'active',
        hostKeysConfirmed: false,
        ...over,
    }) as App.Data.Git.GitConnectionData;

describe('host key state (U03)', () => {
    it('never asks for a host key on an HTTPS connection', () => {
        const https = connection({});

        expect(usesSsh(https)).toBe(false);
        expect(needsHostKeyCheck(https)).toBe(false);
    });

    it('asks on an SSH connection until its host key is confirmed', () => {
        expect(
            needsHostKeyCheck(
                connection({ url: 'ssh://git@git.example.com/app.git' }),
            ),
        ).toBe(true);
        expect(
            needsHostKeyCheck(
                connection({
                    url: 'ssh://git@git.example.com/app.git',
                    hostKeysConfirmed: true,
                }),
            ),
        ).toBe(false);
        expect(
            needsHostKeyCheck(
                connection({
                    url: 'ssh://git@git.example.com/app.git',
                    hostKeysConfirmed: true,
                    status: 'pending',
                }),
            ),
        ).toBe(true);
    });

    it('leaves GitLab and Gitea connections alone', () => {
        expect(
            needsHostKeyCheck(
                connection({ provider: 'gitlab', url: 'ssh://gitlab.com' }),
            ),
        ).toBe(false);
    });
});
