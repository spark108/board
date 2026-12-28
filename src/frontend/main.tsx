import {useEffect, useRef, useState} from 'react'
import {createRoot} from 'react-dom/client'
import {arrayMove} from '@dnd-kit/sortable'
import {Bell, CalendarDays, Check, ChevronDown, Columns3, Download, Ellipsis, Globe2, LayoutGrid, List, LoaderCircle, LockKeyhole, Plus, Search, Settings2, SlidersHorizontal, Star, Tags, Upload, UserPlus, Users, X} from 'lucide-react'
import {ApiError, api, boardHash, day, demoHash, inviteHash, link, type Board, type DialogState, type Directory, type Session, type Submit, type Task} from './api'
import {TagChoices} from './Tags'
import {Dialogs} from './Dialogs'
import {GalleryProvider} from './Images'
import {Login} from './Login'
import {Avatar, CopyButton, Logo, ThemeToggle} from './ui'
import {Views} from './Views'
import './styles.css'

const tabs = [['Доска', Columns3],['Список',List],['Календарь',CalendarDays]] as const
const emptyFilters = {assignee:'',tags:[] as number[],everyTag:false,untagged:false,date:''}
const blank = {boards:[],invitations:[]}

function App() {
  const [session,setSession] = useState<Session>()
  const [directory,setDirectory] = useState<Directory>(blank)
  const [board,setBoard] = useState<Board|null>(null)
  const [modal,setModal] = useState<DialogState>()
  const [menu,setMenu] = useState('')
  const [error,setError] = useState('')
  const [notice,setNotice] = useState('')
  const [loading,setLoading] = useState(true)
  const [busy,setBusy] = useState(false)
  const [mode,setMode] = useState('Доска')
  const [query,setQuery] = useState('')
  const [filters,setFilters] = useState(emptyFilters)
  const search = useRef<HTMLInputElement>(null)
  const epoch = useRef(0)
  const writing = useRef(false)
  const me = session?.me
  const activeTags = filters.tags.filter(id=>board?.tags.some(t=>t.id===id))
  const filterCount = activeTags.length+[filters.assignee,filters.date,filters.untagged].filter(Boolean).length
  const owner = me?.id === board?.owner
  const editable = board?.role==='editor'
  const canInvite = owner || !!board?.can_invite

  function show(value?:DialogState) {setModal(value);setMenu('');setError('');setNotice('')}
  function close() {
    if (inviteHash()) history.replaceState(null,'',link(board?'board/'+board.id:''))
    show()
  }
  function toggle(value:string) { setMenu(menu===value?'':value) }
  function reset() { setFilters(emptyFilters);setQuery('') }
  function resetBoard() { reset();setMode('Доска');setBoard(null);show() }
  function navigate(id:number) {
    history[inviteHash()?'replaceState':'pushState'](null,'',link(id?'board/'+id:''))
    resetBoard()
    void load(true)
  }
  function fail(e:Error) {
    if (e instanceof ApiError && e.status===401 && me) {
      resetBoard()
      setDirectory(blank)
      void api<Session>('session').then(setSession)
    }
    setError(e.message)
  }
  async function load(initial=false) {
    const current = ++epoch.current
    if (initial) setLoading(true)
    try {
      const dir = await api<Directory>('boards')
      if (current!==epoch.current) return
      setDirectory(dir)
      const id = boardHash() || dir.boards.find(b=>b.member)?.id || 0
      if (id && !dir.boards.some(b=>b.id===id)) {
        resetBoard()
        setError('Доска недоступна. Проверьте ссылку или запросите приглашение.')
        return
      }
      const result = id ? await api<Board>('boards/'+id) : null
      if (current!==epoch.current) return
      setBoard(result)
      if (!initial) return
      if (inviteHash()) show({kind:'join'})
      else if (result) {
        history.replaceState(null,'',link('board/'+result.id))
        document.title = result.name+' · Доска'
      }
    } catch(e) {
      if (current===epoch.current) {
        if(e instanceof ApiError && e.status===404) resetBoard()
        fail(e as Error)
      }
    } finally { if(current===epoch.current) setLoading(false) }
  }
  async function start() {
    setError('')
    try {
      let s = await api<Session>('session')
      const key = demoHash()
      if (s.demo && key) {
        history.replaceState(null,'',link('board/1'))
        s = await api<Session>('login',{key,account:1})
      }
      setSession(s)
    } catch(e) {fail(e as Error);setLoading(false)}
  }
  useEffect(()=>{void start()},[])
  useEffect(()=>{
    if (!notice) return
    const timer=setTimeout(()=>setNotice(''),4000)
    return ()=>clearTimeout(timer)
  },[notice])
  useEffect(()=>{
    if(!me) return
    void load(true)
    const pop = ()=>{resetBoard();void load(true)}
    window.addEventListener('hashchange',pop)
    const interval = setInterval(()=>{if(!document.hidden && !writing.current)void load()},15000)
    return ()=>{++epoch.current;clearInterval(interval);window.removeEventListener('hashchange',pop)}
  },[me])
  useEffect(()=>{
    function key(e:KeyboardEvent) {
      if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase()==='k' && !modal) {
        e.preventDefault();search.current?.focus()
      }
      if(e.key==='Escape')setMenu('')
    }
    function click(e:MouseEvent) {
      if(!(e.target as Element).closest('.popup'))setMenu('')
    }
    window.addEventListener('keydown',key)
    window.addEventListener('mousedown',click)
    return ()=>{window.removeEventListener('keydown',key);window.removeEventListener('mousedown',click)}
  },[modal])
  const submit:Submit = async(path,data,onSuccess)=>{
    if (writing.current) return
    writing.current=true;setBusy(true);setError('');setMenu('')
    const current = ++epoch.current
    try {
      const value = await api<{id:number;token:string}>(path,data)
      if (current!==epoch.current) return
      onSuccess?.(value)
      if (path==='archive/import') setNotice(value.id===board?.id?'Доска обновлена из файла':'Доска создана из файла')
      if (current===epoch.current) await load()
    } catch(e) {
      if (current===epoch.current) {
        if (path.endsWith('/move-lane') || path.endsWith('/move')) setBoard(board)
        fail(e as Error)
        if(e instanceof ApiError && [403,404,409].includes(e.status)) await load()
      }
    } finally { setBusy(false);writing.current=false }
  }
  async function logout() {
    try {
      await api('logout',{})
      ++epoch.current
      history.replaceState(null,'',document.baseURI)
      document.title='Доска — задачи команды'
      resetBoard();setDirectory(blank);setSession(undefined)
      await start()
    } catch(e) { fail(e as Error) }
  }
  async function switchDemo(account:number) {
    try {
      const s=await api<Session>('login',{account})
      ++epoch.current
      history.replaceState(null,'',document.baseURI)
      resetBoard();setDirectory(blank);setSession(s)
    } catch(e) {fail(e as Error)}
  }
  if (!session) return <div className="center">{error?<><p>{error}</p><button className="soft" onClick={start}>Повторить</button></>:<LoaderCircle className="spin"/>}</div>
  if (!me) return <Login session={session} onLogin={setSession}/>
  const term = query.trim().toLowerCase()
  const matchingTags = new Set(board?.tags.filter(t=>t.name.toLowerCase().includes(term)).map(t=>t.id))
  const today = day(new Date())
  const tasks = board?.cards.filter(c=>{
    const hasTag = (id:number)=>c.tags.includes(id)
    return (!term || [c.title,c.description].some(s=>s.toLowerCase().includes(term)) || c.tags.some(id=>matchingTags.has(id)))
      && (!filters.assignee || String(c.assignee || 0)===filters.assignee)
      && (!filters.untagged || !c.tags.length)
      && (!activeTags.length || (filters.everyTag?activeTags.every(hasTag):activeTags.some(hasTag)))
      && (!filters.date || (filters.date==='none' ? !c.due : filters.date==='today'?c.due===today :
        c.due && c.due < today && board.lanes.find(l=>l.id===c.lane)?.color!=='green'))
  }) || []
  function move(card:Task,lane:number,before:number|null) {
    if (!board || writing.current) return
    const cards = board.cards.filter(t=>t.id!==card.id)
    cards.splice(before?cards.findIndex(t=>t.id===before):cards.length,0,{...card,lane})
    setBoard({...board,cards})
    submit('boards/'+board.id+'/move',{card:card.id,lane,before,version:card.version})
  }
  function moveLane(lane:number,target:number) {
    if (!board || writing.current || !editable) return
    const from = board.lanes.findIndex(l=>l.id===lane)
    const to = board.lanes.findIndex(l=>l.id===target)
    if (from<0 || to<0 || from===to) return
    setBoard({...board,lanes:arrayMove(board.lanes,from,to)})
    submit('boards/'+board.id+'/move-lane',{lane,target})
  }
  return <GalleryProvider board={board}>
    <header className="top">
      <Logo/><span className="divider"/>
      <button className="switch" onClick={()=>show({kind:'directory'})}><LayoutGrid/>Мои доски<ChevronDown size={16}/></button>
      <div className="search"><Search/><input ref={search} type="search" value={query} placeholder="Поиск задач" aria-label="Поиск задач" onChange={e=>setQuery(e.target.value)}/>
        {!query && <kbd>Ctrl K</kbd>}
      </div>
      <ThemeToggle/>
      <button className="icon bell" aria-label="Приглашения" onClick={()=>show({kind:'inbox'})}><Bell/>{directory.invitations.length>0 && <i/>}</button>
      <span className="divider"/>
      <button className="profile" aria-label="Профиль" onClick={()=>show({kind:'profile'})}><Avatar person={me} size={36}/><ChevronDown size={16}/></button>
    </header>
    {error && !modal && <div role="alert" className="error toast">{error}<button className="icon" title="Закрыть" onClick={()=>setError('')}><X/></button></div>}
    {notice && !error && !modal && <div role="status" className="success toast"><Check size={18}/>{notice}</div>}
    {board ? <main className="workspace">
      <div className="board-heading">
        <h1>{board.name}</h1>
        <button className={'icon star '+(board.favorite?'favorite':'')} aria-pressed={!!board.favorite} title={board.favorite?'Убрать из избранного':'В избранное'} onClick={()=>submit('boards/'+board.id+'/favorite',{})}><Star/></button>
        <span className="privacy">{board.public?<Globe2/>:<LockKeyhole/>}{board.public?'Публичная':'Приватная'}</span>
        <div className="team">
          <button className="avatars" aria-label="Участники" onClick={()=>show({kind:'share'})}>
            {board.members.slice(0,4).map(p=><Avatar person={p} size={34} key={p.id}/>)}
            {board.members.length>4 && <span className="more-people">+{board.members.length-4}</span>}
          </button>
          {canInvite && <button className="soft" onClick={()=>show({kind:'share'})}><UserPlus/>Пригласить</button>}
          <div className="popup">
            <button className="icon" title="Меню доски" aria-expanded={menu==='board'} onClick={()=>toggle('board')}><Ellipsis/></button>
            {menu==='board' && <div className="menu">
              {owner && <button onClick={()=>show({kind:'settings'})}><Settings2/>Настройки доски</button>}
              {editable && <button onClick={()=>show({kind:'tags'})}><Tags/>Теги доски</button>}
              {owner && <button onClick={()=>show({kind:'export'})}><Download/>Экспорт доски</button>}
              {owner && <button onClick={()=>show({kind:'import'})}><Upload/>Импорт в доску</button>}
              {editable && <button onClick={()=>show({kind:'lane'})}><Columns3/>Добавить столбец</button>}
              <button onClick={()=>show({kind:'share'})}><Users/>Участники</button>
              <CopyButton value={link('board/'+board.id)} label="Ссылка на доску"/>
              <button onClick={()=>show({kind:'create'})}><Plus/>Новая доска</button>
            </div>}
          </div>
        </div>
      </div>
      <div className="toolbar">
        <nav>{tabs.map(([name,Icon])=><button key={name} onClick={()=>setMode(name)} className={mode===name?'active':''}><Icon/>{name}</button>)}</nav>
        <div className="tools">
          {!editable && <span className="read-only">Только чтение</span>}
          <div className="popup">
            <button className={'filter '+(filterCount?'applied':'')} onClick={()=>toggle('filters')} aria-expanded={menu==='filters'}><SlidersHorizontal/>Фильтры{filterCount>0 && ' · '+filterCount}</button>
            {menu==='filters' && <div className="menu filters">
              <label>Исполнитель<select value={filters.assignee} onChange={e=>setFilters({...filters,assignee:e.target.value})}><option value="">Все</option><option value="0">Не назначен</option>
                {board.members.map(m=><option key={m.id} value={m.id}>{m.name}{m.phantom?' · Ожидает входа':''}</option>)}</select></label>
              <div className="filter-tags">
                <div className="line"><strong>Теги</strong>
                  <label className="check"><input type="checkbox" checked={filters.untagged}
                    onChange={e=>setFilters({...filters,tags:[],untagged:e.target.checked,everyTag:false})}/>Без тегов</label>
                </div>
                <TagChoices tags={board.tags} ids={activeTags} onChange={tags=>setFilters({...filters,tags,untagged:false})}/>
                {activeTags.length>1 && <select aria-label="Совпадение тегов" value={filters.everyTag?'all':'any'}
                  onChange={e=>setFilters({...filters,everyTag:e.target.value==='all'})}>
                  <option value="any">Любой из выбранных</option><option value="all">Все выбранные</option>
                </select>}
              </div>
              <label>Срок<select value={filters.date} onChange={e=>setFilters({...filters,date:e.target.value})}><option value="">Любой</option><option value="today">Сегодня</option><option value="late">Просрочено</option><option value="none">Не указан</option></select></label>
              <div className="line"><button className="soft" onClick={()=>setFilters(emptyFilters)}>Сбросить</button><button className="primary" onClick={()=>setMenu('')}><Check/>Готово</button></div>
            </div>}
          </div>
          {editable && <button className="primary" onClick={()=>show({kind:board.lanes.length?'card':'lane'})}><Plus/>{board.lanes.length?'Создать задачу':'Создать столбец'}</button>}
        </div>
      </div>
      {(filterCount>0 || query) && <div className="results">Найдено задач · {tasks.length}<button onClick={reset}>Сбросить<X/></button></div>}
      <Views mode={mode} board={board} tasks={tasks} show={show} move={move} moveLane={moveLane}/>
    </main> : loading ? <div className="center"><LoaderCircle className="spin"/></div> :
      <main className="center empty">
        <div className="empty-art"><Columns3/></div>
        <h1>Ваши доски</h1><p>Создайте доску для своих задач или откройте доступную вам доску.</p>
        <div className="row"><button className="primary" onClick={()=>show({kind:'create'})}><Plus/>Создать доску</button>
          <button className="soft" onClick={()=>show({kind:'directory'})}><LayoutGrid/>Все доски</button></div>
      </main>}
    {modal && <Dialogs key={modal.kind} modal={modal} me={me} board={board} directory={directory} error={error} busy={busy} show={show}
      close={close} submit={submit} navigate={navigate} logout={logout} invite={inviteHash()} switchDemo={session.demo?switchDemo:undefined}/>}
  </GalleryProvider>
}
createRoot(document.getElementById('root')!).render(<App/>)
