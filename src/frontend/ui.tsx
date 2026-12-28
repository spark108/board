import {useEffect, useRef, useState, type ReactNode} from 'react'
import {Check, Copy, Moon, Sun, X} from 'lucide-react'
import {labels, type Person} from './api'

export function Logo() {
  return <div className="logo"><img src="assets/mark.svg" alt="" width="34" height="34"/>Доска</div>
}
export function ThemeToggle({labelled=false}:{labelled?:boolean}) {
  const [dark,setDark] = useState(document.documentElement.dataset.theme==='dark')
  useEffect(()=>{
    const update=()=>setDark(document.documentElement.dataset.theme==='dark')
    window.addEventListener('themechange',update)
    return ()=>window.removeEventListener('themechange',update)
  },[])
  const label = dark?'Светлая тема':'Тёмная тема'
  return <button type="button" className={labelled?'soft':'icon theme'} title={label} aria-label={label} onClick={()=>{
    const next=dark?'light':'dark'
    document.documentElement.dataset.theme=next
    try { localStorage.setItem('doska.theme',next) } catch { /* private browsing */ }
    window.dispatchEvent(new Event('themechange'))
  }}>{dark?<Sun/>:<Moon/>}{labelled && label}</button>
}
export function Avatar({person, size=28}:{person:Pick<Person,'name'|'photo'|'phantom'>; size?:number}) {
  const [broken,setBroken] = useState(false)
  const letters = person.name.split(' ').map(s=>s[0]).slice(0,2).join('')
  return <span className={'avatar'+(person.phantom?' pending':'')} style={{width:size,height:size,fontSize:size*.38}} title={person.name+(person.phantom?' · Ожидает входа':'')}>
    {person.photo && !broken ? <img alt={person.name} src={person.photo} referrerPolicy="no-referrer" onError={()=>setBroken(true)}/> : letters}
  </span>
}
export function Tag({value}:{value:string}) {
  return value ? <span className={'tag tag'+labels.indexOf(value)}>{value}</span> : null
}
export function Modal({title,children,close,error,wide=false}:{title:string;children:ReactNode;close:()=>void;error?:string;wide?:boolean}) {
  const ref = useRef<HTMLDialogElement>(null)
  useEffect(()=>{
    const d = ref.current!
    d.showModal()
    d.querySelector<HTMLElement>('[data-focus]')?.focus()
    return ()=>d.close()
  },[])
  return <dialog ref={ref} className={wide?'wide':''} aria-label={title} onCancel={e=>{if(e.target===ref.current){e.preventDefault();close()}}}
    onClick={e=>{ if(e.target===ref.current) close() }}>
    <div className="modal-body">
      <div className="line"><h2>{title}</h2><button className="icon" aria-label="Закрыть" onClick={close}><X size={20}/></button></div>
      {children}
      {error && <div className="error" role="alert">{error}</div>}
    </div>
  </dialog>
}
export function CopyButton({value,label='Скопировать'}:{value:string;label?:string}) {
  const [copied,setCopied] = useState(false)
  return <button type="button" className="soft" onClick={async()=>{
    try { await navigator.clipboard.writeText(value); setCopied(true); setTimeout(()=>setCopied(false),2000) }
    catch { window.prompt('Скопируйте текст',value) }
  }}>{copied?<Check/>:<Copy/>}{copied?'Скопировано':label}</button>
}
