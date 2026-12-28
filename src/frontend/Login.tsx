import {useEffect, useState} from 'react'
import {KeyRound, LoaderCircle} from 'lucide-react'
import {api, demoPeople, type Session} from './api'
import {Logo, ThemeToggle} from './ui'

declare global {
  interface Window {
    Telegram?: {Login:{auth:(opts:object, done:(result:{id_token?:string;error?:string})=>void)=>void}}
  }
}

export function Login({session,onLogin}:{session:Session;onLogin:(value:Session)=>void}) {
  const [ready,setReady] = useState(!!window.Telegram)
  const [key,setKey] = useState('')
  const [account,setAccount] = useState(1)
  const [error,setError] = useState('')
  const [busy,setBusy] = useState(false)
  useEffect(()=>{
    if (session.demo || !session.clientId || window.Telegram) return
    const script = document.createElement('script')
    script.src='https://oauth.telegram.org/js/telegram-login.js?6'
    script.onload=()=>setReady(true)
    script.onerror=()=>setError('Не удалось загрузить Telegram Login. Проверьте подключение.')
    document.head.appendChild(script)
    return ()=>script.remove()
  },[session])
  function login(data:object) {
    setBusy(true)
    setError('')
    api<Session>('login',data).then(onLogin).catch(e=>setError(e.message)).finally(()=>setBusy(false))
  }
  return <main className="auth-page">
    <section className="auth">
      <ThemeToggle/>
      <Logo/>
      <div className="auth-cover"/>
      <h1>{session.demo?'Демоверсия':'Вход через Telegram'}</h1>
      {session.demo ? <form onSubmit={e=>{e.preventDefault();login({key,account})}}>
        <label>Демопрофиль<select value={account} onChange={e=>setAccount(+e.target.value)}>
          {demoPeople.map((name,i)=><option value={i+1} key={i}>{name}</option>)}
        </select></label>
        <label>Ключ из локальной демоссылки<input required type="password" value={key} onChange={e=>setKey(e.target.value)}/></label>
        <button className="primary" disabled={busy}><KeyRound/>Войти в деморежим</button>
      </form> : <>
        <p>Войдите через Telegram. Если вы здесь впервые, мы создадим аккаунт автоматически.</p>
        <button className="telegram" disabled={!ready || busy || !session.clientId} onClick={()=>{
          setError('')
          window.Telegram?.Login.auth({client_id:Number(session.clientId),scope:['profile'],lang:'ru',nonce:session.nonce},res=>{
            if (res?.id_token) login({token:res.id_token})
            else setError('Вход не завершён. Попробуйте ещё раз.')
          })
        }}>
          {busy ? <LoaderCircle className="spin"/> : <svg viewBox="0 0 24 24" fill="currentColor"><path d="M21.98 3.8 18.9 19.48c-.22 1.12-.85 1.4-1.8.88l-5.01-3.68-2.42 2.34c-.27.26-.5.49-1 .49l.36-5.1 9.3-8.38c.41-.37-.1-.58-.64-.22L6.18 13.04l-4.95-1.55c-1.08-.34-1.1-1.08.23-1.6l19.3-7.43c.89-.33 1.65.2 1.22 1.34Z"/></svg>}
          Войти через Telegram
        </button>
        {!session.clientId && <small>Администратору нужно указать Client ID бота в настройках сайта.</small>}
      </>}
      {error && <div className="error" role="alert">{error}</div>}
    </section>
  </main>
}
