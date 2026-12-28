import { createServer } from 'node:http';

const server = createServer((req, res) => {
    if (req.url !== '/slow') {
        res.end('ok\n');
        return;
    }

    setTimeout(() => res.end('done\n'), 3000);
});

server.listen(Number(process.env.PORT ?? 3000), '0.0.0.0');

let signals = 0;

for (const signal of ['SIGTERM', 'SIGINT']) {
    process.on(signal, () => {
        signals += 1;
        console.log(`stop signal ${signals}`);
        server.close(() => {
            console.log('clean exit');
            process.exit(0);
        });
    });
}
