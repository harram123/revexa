import React,{useLayoutEffect,useRef} from 'react';
import {createPortal} from 'react-dom';
import {menuPosition} from './messageMenuPosition';

export default function MessageMenu({anchor,mine,onClose,children}){
  const panel=useRef(null),close=useRef(onClose);close.current=onClose;
  useLayoutEffect(()=>{
    const el=panel.current,button=anchor.current;if(!el||!button)return;
    let raf=0;
    const position=()=>{
      const v=window.visualViewport;
      const viewport={left:v?.offsetLeft||0,top:v?.offsetTop||0,right:(v?.offsetLeft||0)+(v?.width||document.documentElement.clientWidth),bottom:(v?.offsetTop||0)+(v?.height||window.innerHeight)};
      const a=button.getBoundingClientRect(),bounds=button.closest('.cvchat-timeline')?.getBoundingClientRect();
      if(!button.isConnected||(bounds&&(a.bottom<=bounds.top||a.top>=bounds.bottom||a.right<=bounds.left||a.left>=bounds.right))){close.current();return;}
      el.style.width=Math.min(248,Math.max(1,viewport.right-viewport.left-16))+'px';
      el.style.maxHeight=Math.max(1,viewport.bottom-viewport.top-16)+'px';
      const pos=menuPosition(a,el.getBoundingClientRect(),viewport,bounds,mine);
      el.style.left=pos.left+'px';el.style.top=pos.top+'px';el.style.visibility='visible';
    };
    const schedule=()=>{cancelAnimationFrame(raf);raf=requestAnimationFrame(position)};
    const outside=e=>{if(!el.contains(e.target)&&!button.contains(e.target))close.current()};
    const keys=e=>{if(e.key==='Escape'){e.stopPropagation();close.current();button.focus()}};
    position();
    document.addEventListener('pointerdown',outside,true);document.addEventListener('keydown',keys,true);window.addEventListener('scroll',schedule,true);window.addEventListener('resize',schedule);
    window.visualViewport?.addEventListener('resize',schedule);window.visualViewport?.addEventListener('scroll',schedule);
    const observer=typeof ResizeObserver!=='undefined'?new ResizeObserver(schedule):null;observer?.observe(el);observer?.observe(button);
    el.querySelector('button')?.focus({preventScroll:true});
    return()=>{cancelAnimationFrame(raf);observer?.disconnect();document.removeEventListener('pointerdown',outside,true);document.removeEventListener('keydown',keys,true);window.removeEventListener('scroll',schedule,true);window.removeEventListener('resize',schedule);window.visualViewport?.removeEventListener('resize',schedule);window.visualViewport?.removeEventListener('scroll',schedule)};
  },[anchor,mine]);
  return createPortal(<div ref={panel} className="cvchat-message-menu cvchat-menu-portal" aria-label="Message actions" role="group" style={{visibility:'hidden'}} onClick={e=>e.stopPropagation()}><div className="crm-menu-head"><span>Message actions</span><button type="button" className="crm-menu-close" aria-label="Close message actions" title="Close" onClick={()=>{onClose();anchor.current?.focus()}}>×</button></div>{children}</div>,document.body);
}
