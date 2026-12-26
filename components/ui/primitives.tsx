import {clsx} from 'clsx';
import {twMerge} from 'tailwind-merge';
import type {ButtonHTMLAttributes,HTMLAttributes} from 'react';
export function cn(...v:Parameters<typeof clsx>){return twMerge(clsx(...v))}
// Source-owned, shadcn-style primitives; no runtime CLI dependency.
export function Button({className,...p}:ButtonHTMLAttributes<HTMLButtonElement>){return <button className={cn('btn',className)} {...p}/>}
export function Card({className,...p}:HTMLAttributes<HTMLDivElement>){return <div className={cn('panel',className)} {...p}/>}
export function Badge({children}:{children:React.ReactNode}){const s=String(children);return <span className={'status '+(/Approved|Completed|Active$|Billable$/.test(s)&&!s.startsWith('Non-')&&!s.startsWith('Inactive')?'good':/Rejected|Blocked|Inactive/.test(s)?'bad':/Pending|Review|High|Hold/.test(s)?'warn':'neutral')}>{children}</span>}
