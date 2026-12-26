import {fileURLToPath} from 'node:url';

const basePath = process.env.NEXT_PUBLIC_BASE_PATH || '';

/** @type {import('next').NextConfig} */
const config = {
  output: 'export',
  ...(basePath ? {basePath} : {}),
  outputFileTracingRoot: fileURLToPath(new URL('.', import.meta.url)),
};

export default config;
