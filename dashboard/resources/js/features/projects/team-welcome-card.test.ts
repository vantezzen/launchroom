import { describe, expect, it } from 'vitest';
import { welcomeStarts } from './team-welcome-card';

const base: App.Data.Projects.TeamWelcomeData = {
    teamName: 'Dev’s team',
    line: 'Mara added you as a developer. You deploy and edit projects.',
    canCreateProject: true,
    projectName: 'shop',
    projectHref: '/p/prj_1/env_1',
};

describe('welcomeStarts', () => {
    it('offers the newest project, a new project and search to a developer', () => {
        expect(welcomeStarts(base).map((start) => start.key)).toEqual([
            'project',
            'new',
            'search',
        ]);
    });

    it('never offers creating a project to someone who may not', () => {
        expect(
            welcomeStarts({ ...base, canCreateProject: false }).map(
                (start) => start.key,
            ),
        ).toEqual(['project', 'search']);
    });

    it('starts with a new project when the team has none', () => {
        expect(
            welcomeStarts({
                ...base,
                projectName: null,
                projectHref: null,
            }).map((start) => start.key),
        ).toEqual(['new', 'search']);
    });
});
