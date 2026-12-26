'use client';

import {useEffect, useState} from 'react';
import {fileUrl, filesPath, request, staticPreview} from '@/lib/client';
import {Button} from './ui/primitives';

type Attachment = {id: string; name: string; mime: string; size: number};
const accepted = '.jpg,.jpeg,.png,.gif,.webp,.mp4,.webm,.pdf';

export default function Attachments({module, id, editable}: {module: string; id: string; editable: boolean}) {
  const [files, setFiles] = useState<Attachment[]>([]);
  const [busy, setBusy] = useState(!staticPreview);
  const [error, setError] = useState('');
  const [notice, setNotice] = useState('');
  const path = filesPath(module, id);
  useEffect(() => {
    if (staticPreview) return;
    let active = true;
    request(path).then(result => {
      if (active) setFiles(result.data);
    }).catch((failure: Error) => {
      if (active) setError(failure.message);
    }).finally(() => {
      if (active) setBusy(false);
    });
    return () => { active = false; };
  }, [path]);

  async function change(file?: File, existing?: Attachment) {
    if (busy) return;
    setBusy(true);
    setError('');
    setNotice('');
    const target = filesPath(module, id, existing?.id);
    try {
      if (file) {
        const form = new FormData();
        form.append('file', file);
        const result = await request(target, 'POST', form);
        setFiles(current => existing ? current.map(item => item.id === existing.id ? result.data : item) : [result.data, ...current]);
        setNotice(existing ? 'Attachment replaced.' : 'Attachment uploaded.');
      } else if (existing) {
        await request(target, 'DELETE');
        setFiles(current => current.filter(item => item.id !== existing.id));
        setNotice('Attachment removed.');
      }
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'Attachment request failed.');
    } finally {
      setBusy(false);
    }
  }

  return <section className="drawer-actions">
    <h3>Attachments</h3>
    {staticPreview && <small className="muted">File uploads require the Laravel PHP backend (unavailable on static GitHub Pages).</small>}
    {!staticPreview && editable && <label>Upload image, video or PDF<input type="file" accept={accepted} disabled={busy} onChange={event => {
      const file = event.currentTarget.files?.[0];
      event.currentTarget.value = '';
      if (file) void change(file);
    }}/></label>}
    {busy && <small role="status">Working with attachments…</small>}
    {notice && <small role="status">{notice}</small>}
    {error && <div className="error" role="alert">{error}</div>}
    {files.map(file => <div className="drawer-actions" key={file.id}>
      <a href={fileUrl(filesPath(module, id, file.id))} target="_blank" rel="noreferrer">{file.name}</a>
      {editable && <div className="inline">
        <label>Replace <input type="file" aria-label={'Replace ' + file.name} accept={accepted} disabled={busy} onChange={event => {
          const replacement = event.currentTarget.files?.[0];
          event.currentTarget.value = '';
          if (replacement) void change(replacement, file);
        }}/></label>
        <Button className="danger" disabled={busy} onClick={() => {
          if (confirm('Remove this attachment?')) void change(undefined, file);
        }}>Remove</Button>
      </div>}
    </div>)}
  </section>;
}
