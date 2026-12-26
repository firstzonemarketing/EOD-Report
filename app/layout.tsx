import './globals.css';
import type {Metadata} from 'next';
export const metadata:Metadata={title:'Daily Activity | Workspace',description:'Employee activity and reporting portal'};
export default function Layout({children}:{children:React.ReactNode}){return <html lang="en"><body>{children}</body></html>}
