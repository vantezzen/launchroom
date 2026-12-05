import { describe, expect, it } from 'vitest';
import {
    fitWords,
    largerThanBiggest,
    memoryWords,
    startNeedMb,
    templateFit,
} from './fit';

type Preview = App.Data.Blueprints.BlueprintPreviewData;

function service(memoryMb: number, replicas = 1) {
    return {
        memoryMb,
        replicas,
    } as App.Data.Blueprints.BlueprintServicePreviewData;
}

function preview(...services: ReturnType<typeof service>[]): Preview {
    return {
        services,
        edges: [],
        cpus: 1,
        memoryMb: services.reduce((sum, s) => sum + s.memoryMb * s.replicas, 0),
        volumes: 0,
        sharedVariables: 0,
    };
}

const room = (freeMb: number | null, largestMb: number | null = 4096) => ({
    server: 'fra-1',
    freeMb,
    largestMb,
    replicaMemoryMb: 128,
});

describe('templateFit', () => {
    it('fits when every limit fits in the free memory', () => {
        const fit = templateFit(
            preview(service(512), service(512)),
            room(2150),
        );

        expect(fit).toEqual({ kind: 'fits', server: 'fra-1', freeMb: 2150 });
        expect(fitWords(fit)?.title).toBe('Fits on fra-1 (2.1 GB free)');
    });

    it('starts when the start need fits but the limits do not', () => {
        const fit = templateFit(
            preview(service(1024), service(1024)),
            room(600),
        );

        expect(fit).toMatchObject({
            kind: 'tight',
            needMb: 256,
            limitMb: 2048,
        });
        expect(fitWords(fit)?.title).toBe('Starts on fra-1 (600 MB free)');
        expect(fitWords(fit)?.line).toContain('can use up to 2 GB');
    });

    it('warns when even the start need does not fit', () => {
        const fit = templateFit(
            preview(service(512, 3), service(64)),
            room(300),
        );

        expect(fit).toMatchObject({ kind: 'short', needMb: 448 });
        expect(fitWords(fit)).toMatchObject({
            tone: 'warning',
            title: 'Not enough free memory on fra-1',
        });
    });

    it('says nothing without a reading or a server', () => {
        expect(templateFit(preview(service(512)), room(null))).toEqual({
            kind: 'unknown',
        });
        expect(fitWords(templateFit(preview(service(512)), null))).toBeNull();
    });
});

describe('startNeedMb', () => {
    it('takes the smaller of the limit and the start share per replica', () => {
        expect(startNeedMb(preview(service(64), service(512, 2)), 128)).toBe(
            64 + 256,
        );
    });
});

describe('largerThanBiggest', () => {
    it('compares the limits with the biggest server', () => {
        expect(largerThanBiggest(preview(service(5000)), room(100, 4096))).toBe(
            true,
        );
        expect(largerThanBiggest(preview(service(1024)), room(100, 4096))).toBe(
            false,
        );
        expect(largerThanBiggest(preview(service(9999)), room(100, null))).toBe(
            false,
        );
        expect(largerThanBiggest(preview(service(9999)), null)).toBe(false);
    });
});

describe('memoryWords', () => {
    it('writes megabytes under a gigabyte and one decimal above', () => {
        expect(memoryWords(512)).toBe('512 MB');
        expect(memoryWords(1024)).toBe('1 GB');
        expect(memoryWords(2560)).toBe('2.5 GB');
    });
});
