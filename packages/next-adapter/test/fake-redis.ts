import net from 'node:net';

import { encodeCommand, parseReply } from '../dist/cache/resp.mjs';

type Value = Buffer | Map<string, Buffer>;

/**
 * An in-process RESP server with the commands the shared cache uses (AUTH,
 * SELECT, PING, GET, SET [PX], HMGET, HSET, DEL), so the handlers are tested
 * over a real socket. `password` makes AUTH required; `stall` stops answering.
 */
export class FakeRedis {
  readonly data = new Map<string, Value>();
  readonly expiries = new Map<string, number>();
  readonly commands: string[][] = [];
  stall = false;
  private server: net.Server;
  private sockets = new Set<net.Socket>();

  private readonly password: string | undefined;

  constructor(password?: string) {
    this.password = password;
    this.server = net.createServer((socket) => this.accept(socket));
  }

  async start(): Promise<string> {
    await new Promise<void>((resolve) => this.server.listen(0, '127.0.0.1', resolve));
    return this.url();
  }

  url(password = this.password): string {
    const { port } = this.server.address() as net.AddressInfo;
    return `redis://${password ? `default:${encodeURIComponent(password)}@` : ''}127.0.0.1:${port}`;
  }

  async stop(): Promise<void> {
    for (const s of this.sockets) s.destroy();
    await new Promise<void>((resolve) => this.server.close(() => resolve()));
  }

  private accept(socket: net.Socket): void {
    this.sockets.add(socket);
    socket.on('close', () => this.sockets.delete(socket));
    let authed = !this.password;
    let buf = Buffer.alloc(0);
    socket.on('data', (chunk) => {
      buf = Buffer.concat([buf, chunk]);
      let offset = 0;
      for (;;) {
        const r = parseReply(buf, offset);
        if (typeof r === 'symbol') break;
        offset = r.next;
        const args = (r.value as Buffer[]).map((b) => Buffer.from(b));
        const name = args[0]!.toString().toUpperCase();
        this.commands.push([name, ...args.slice(1).map((a) => a.toString())]);
        if (this.stall) continue;
        if (name === 'AUTH') {
          const pass = args[args.length - 1]!.toString();
          authed = pass === this.password;
          socket.write(authed ? '+OK\r\n' : '-WRONGPASS invalid password\r\n');
          continue;
        }
        if (!authed) {
          socket.write('-NOAUTH Authentication required.\r\n');
          continue;
        }
        socket.write(this.run(name, args.slice(1)));
      }
      buf = buf.subarray(offset);
    });
  }

  private live(key: string): Value | undefined {
    const exp = this.expiries.get(key);
    if (exp !== undefined && exp <= Date.now()) {
      this.data.delete(key);
      this.expiries.delete(key);
    }
    return this.data.get(key);
  }

  private run(name: string, args: Buffer[]): Buffer | string {
    const key = args[0]?.toString() ?? '';
    switch (name) {
      case 'PING':
        return '+PONG\r\n';
      case 'SELECT':
        return '+OK\r\n';
      case 'GET': {
        const v = this.live(key);
        if (v === undefined) return '$-1\r\n';
        if (!Buffer.isBuffer(v)) return '-WRONGTYPE\r\n';
        return Buffer.concat([Buffer.from(`$${v.length}\r\n`), v, Buffer.from('\r\n')]);
      }
      case 'SET': {
        this.data.set(key, args[1]!);
        this.expiries.delete(key);
        if (args[2]?.toString().toUpperCase() === 'PX') this.expiries.set(key, Date.now() + Number(args[3]!.toString()));
        return '+OK\r\n';
      }
      case 'DEL':
        return `:${this.data.delete(key) ? 1 : 0}\r\n`;
      case 'HSET': {
        let h = this.live(key);
        if (!(h instanceof Map)) {
          h = new Map();
          this.data.set(key, h);
        }
        let added = 0;
        for (let i = 1; i + 1 < args.length; i += 2) {
          if (!h.has(args[i]!.toString())) added++;
          h.set(args[i]!.toString(), args[i + 1]!);
        }
        return `:${added}\r\n`;
      }
      case 'HMGET': {
        const h = this.live(key);
        const fields = args.slice(1).map((f) => (h instanceof Map ? (h.get(f.toString()) ?? null) : null));
        return encodeReplyArray(fields);
      }
      default:
        return `-ERR unknown command '${name}'\r\n`;
    }
  }
}

function encodeReplyArray(items: Array<Buffer | null>): Buffer {
  const parts: Buffer[] = [Buffer.from(`*${items.length}\r\n`)];
  for (const i of items) parts.push(i === null ? Buffer.from('$-1\r\n') : Buffer.concat([Buffer.from(`$${i.length}\r\n`), i, Buffer.from('\r\n')]));
  return Buffer.concat(parts);
}

export { encodeCommand };
