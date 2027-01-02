import path from 'node:path';
import { fileURLToPath } from 'node:url';

const libDir = path.dirname( fileURLToPath( import.meta.url ) );
export const e2eDir = path.resolve( libDir, '..' );
export const rootDir = path.resolve( e2eDir, '../..' );

const required = ( name ) => {
    const value = process.env[ name ];
    if ( ! value || ! value.trim() ) {
        console.error( `Missing required environment variable: ${ name }` );
        process.exit( 1 );
    }
    return value;
};

export const config = {
    baseUrl: process.env.E2E_BASE_URL || 'http://192.168.1.51:8081',
    user: required( 'E2E_USER' ),
    pass: required( 'E2E_PASS' ),
    outDir: process.env.E2E_OUT_DIR || path.join( e2eDir, 'screenshots' ),
    chromePath: process.env.E2E_CHROME_PATH || '/usr/bin/google-chrome',
    e2eDir,
    rootDir,
    db: {
        user: process.env.E2E_DB_USER || 'nexopos',
        pass: () => required( 'E2E_DB_PASS' ),
        name: process.env.E2E_DB_NAME || 'nexopos_dev',
        phpContainer: process.env.E2E_PHP_CONTAINER || 'nexopos-php',
        dbContainer: process.env.E2E_DB_CONTAINER || 'nexopos-db',
        workerContainer: process.env.E2E_WORKER_CONTAINER || 'nexopos-worker',
    },
};
