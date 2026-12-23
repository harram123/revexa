import React, {useState} from 'react';

// One component for every avatar, with a stable image URL and a broken-image fallback.
export default function Avatar({u, className='avatar', style, preview, eager=false, children}) {
    const src = preview || u?.profile_photo_url || null;
    const [failed, setFailed] = useState(null);
    const initials = (u?.name || '').trim().split(/\s+/).filter(Boolean).slice(0,2)
        .map(word => Array.from(word)[0]).join('').toUpperCase() || '?';
    return <span className={`${className} crm-avatar`} style={style} aria-hidden="true">
        <span className="crm-avatar-initials">{initials}</span>
        {src && failed !== src && <img key={src} className="crm-avatar-photo" src={src} alt="" loading={eager?'eager':'lazy'} decoding="async" draggable={false} onError={()=>setFailed(src)}/>}
        {children}
    </span>;
}
