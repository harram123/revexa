import {AlertPopup} from './Popup';import {askConfirm} from './popupState';
import Icon from './Icon';
import React, {useEffect,useRef,useState} from 'react';
import Avatar from './Avatar';

const LIMIT = 2 * 1024 * 1024;
const ACCEPT = ['image/jpeg','image/png','image/webp'];

// Generate a small avatar in the browser, not a 2 MB download for every contact.
// Preserve aspect ratio and transparency. Fall back to the original if encoding is unavailable.
async function preparePhoto(file, url) {
    const image = new Image();
    image.src = url;
    try { await image.decode(); } catch { throw Error('This image cannot be opened. Choose another photo.'); }
    const w = image.naturalWidth, h = image.naturalHeight;
    if (!w || !h || w > 4096 || h > 4096) throw Error('Photo dimensions must not exceed 4096 × 4096 pixels.');
    const scale = Math.min(1,512/Math.max(w,h));
    const canvas = document.createElement('canvas');
    canvas.width = Math.max(1,Math.round(w*scale));
    canvas.height = Math.max(1,Math.round(h*scale));
    try {
        const ctx = canvas.getContext('2d');
        if (!ctx) return file;
        ctx.drawImage(image,0,0,canvas.width,canvas.height);
        const blob = await new Promise(resolve=>canvas.toBlob(resolve,'image/webp',0.84));
        if (blob && ACCEPT.includes(blob.type) && blob.size && blob.size <= LIMIT) {
            const ext = {'image/jpeg':'jpg','image/png':'png','image/webp':'webp'}[blob.type];
            return new File([blob],`profile-photo.${ext}`,{type:blob.type});
        }
    } catch { /* Server still validates the original image. */ }
    return file;
}

export default function ProfilePhoto({readOnly=false,user,api,update,notify,busy,setBusy}) {
    const input = useRef(null);
    const [selection,setSelection] = useState(null);
    const [preview,setPreview] = useState(null);
    const [error,setError] = useState('');
    useEffect(()=>{
        if (!selection) { setPreview(null); return; }
        const url=URL.createObjectURL(selection); setPreview(url);
        return ()=>URL.revokeObjectURL(url);
    },[selection]);
    function choose(event) {
        const file=event.target.files?.[0];
        event.target.value='';
        if (!file) return;
        setError('');setSelection(null);
        if (!ACCEPT.includes(file.type) || !/\.(jpe?g|png|webp)$/i.test(file.name)) { setError('Choose a JPG, PNG or WEBP photo.'); return; }
        if (!file.size || file.size > LIMIT) { setError('Photo must be between 1 byte and 2 MB.'); return; }
        setSelection(file);
    }
    async function save() {
        if (readOnly || !selection || !preview || busy) return;
        setBusy(true);setError('');
        try {
            const photo=await preparePhoto(selection,preview);
            const body=new FormData();body.append('photo',photo);
            const updated=await api('/profile/photo','POST',body);
            update(updated);setSelection(null);notify('Profile photo updated.');
        } catch(e) {setError(e.message||'Unable to upload the photo.');}
        finally {setBusy(false);}
    }
    async function remove() {
        if (readOnly || busy || !user.profile_photo_url || !(await askConfirm('Remove your profile photo?',{confirmLabel:'Remove photo'}))) return;
        setBusy(true);setError('');
        try {const updated=await api('/profile/photo','DELETE');update(updated);setSelection(null);notify('Profile photo removed.');}
        catch(e) {setError(e.message||'Unable to remove the photo.');}
        finally {setBusy(false);}
    }
    return <section className="panel profile-photo-panel" aria-labelledby="profile-photo-title" aria-busy={busy}>
        <div className="profile-photo-heading"><div><h2 id="profile-photo-title">Profile photo</h2><p>Personalize how you appear to your team.</p></div></div>
        <div className="profile-photo-content">
            <Avatar u={user} className="avatar profile-photo-avatar" preview={preview} eager/>
            <div className="profile-photo-meta"><strong>{user.name}</strong><small>{user.role}</small><p>{selection?`Selected: ${selection.name}`:'JPG, PNG or WEBP · Up to 2 MB'}</p></div>
        </div>
        <input ref={input} type="file" accept="image/jpeg,image/png,image/webp,.jpg,.jpeg,.png,.webp" className="profile-photo-input" onChange={choose} aria-label="Choose profile photo" tabIndex={-1} disabled={busy||readOnly}/>
        {!readOnly?<div className="profile-photo-actions">
            <button type="button" className="secondary" disabled={busy} onClick={()=>input.current?.click()}>{user.profile_photo_url?'Change photo':'Choose photo'}</button>
            {selection?<><button type="button" disabled={busy||!preview} onClick={save}>{busy?'Saving…':'Upload photo'}</button><button type="button" className="secondary" disabled={busy} onClick={()=>{setSelection(null);setError('')}}>Cancel</button></>:user.profile_photo_url&&<button type="button" className="profile-photo-remove secondary" disabled={busy} onClick={remove}><Icon name="ban"/> Remove photo</button>}
        </div>:<small>Photo changes are restricted by your administrator.</small>}
        <AlertPopup message={error} error title="Profile photo" onClose={()=>setError('')}/>
        <small>Visible only to authorized members of your workspace.</small>
    </section>;
}
