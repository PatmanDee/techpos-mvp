// Retries file operations that Windows refuses with EBADF ("The handle is
// invalid") because a security program's file filter interferes. A retry
// succeeds within a few tries. Load with NODE_OPTIONS=--require=<this file>.
const fs = require('node:fs');
const { syncBuiltinESMExports } = require('node:module');

const NAMES = ['rm', 'rmdir', 'unlink', 'rename'];
const TRIES = 60;
const DELAY_MS = 15;
const refused = (error) => error?.code === 'EBADF';
const pause = new Int32Array(new SharedArrayBuffer(4));

for (const name of NAMES) {
    const sync = fs[`${name}Sync`];
    fs[`${name}Sync`] = (...args) => {
        for (let tries = 1; ; tries++) {
            try {
                return sync(...args);
            } catch (error) {
                if (!refused(error) || tries >= TRIES) throw error;
                Atomics.wait(pause, 0, 0, DELAY_MS);
            }
        }
    };

    const promised = fs.promises[name];
    fs.promises[name] = async (...args) => {
        for (let tries = 1; ; tries++) {
            try {
                return await promised(...args);
            } catch (error) {
                if (!refused(error) || tries >= TRIES) throw error;
                await new Promise((resolve) => setTimeout(resolve, DELAY_MS));
            }
        }
    };

    const callback = fs[name];
    fs[name] = (...args) => {
        const done = args.pop();
        let tries = 0;
        const attempt = () =>
            callback(...args, (error) => {
                if (refused(error) && ++tries < TRIES) setTimeout(attempt, DELAY_MS);
                else done(error);
            });
        attempt();
    };
}

syncBuiltinESMExports();
