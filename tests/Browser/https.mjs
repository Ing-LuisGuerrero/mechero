import { readFileSync } from 'node:fs';
import { connect } from 'node:net';
import { dirname, join } from 'node:path';
import { createServer } from 'node:tls';

const directory = dirname(process.env.MECHERO_BROWSER_DATABASE);
const server = createServer({
    key: readFileSync(join(directory, 'key.pem')),
    cert: readFileSync(join(directory, 'cert.pem')),
});

server.on('secureConnection', (browser) => {
    const backend = connect(8124, '127.0.0.1');
    browser.on('error', () => backend.destroy());
    backend.on('error', () => browser.destroy());
    browser.pipe(backend).pipe(browser);
});
server.listen(8123, '127.0.0.1');
