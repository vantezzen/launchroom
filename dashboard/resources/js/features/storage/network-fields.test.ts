import { describe, expect, it } from 'vite-plus/test';
import { splitAddress } from './network-fields';

describe('splitAddress', () => {
    it('takes an address as storages show it apart', () => {
        expect(splitAddress(' nas.example.com:/volume1/apps ')).toEqual({
            host: 'nas.example.com',
            path: '/volume1/apps',
        });
        expect(splitAddress('[fd00::20]:/')).toEqual({
            host: '[fd00::20]',
            path: '/',
        });
    });

    it('leaves an address alone, IPv6 included', () => {
        expect(splitAddress('192.168.1.20')).toBeNull();
        expect(splitAddress('fd00::20')).toBeNull();
    });
});
