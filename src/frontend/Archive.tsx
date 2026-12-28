import {useEffect, useRef, useState, type FormEvent} from 'react'
import {Columns3, Download, FileArchive, FileUp, LoaderCircle, Upload} from 'lucide-react'
import {api, downloadBoard, roles, type Board, type Lane, type Role, type Submit} from './api'
import {Modal} from './ui'

const options = {comments:'Комментарии',attachments:'Вложения',members:'Участники'}
type Flags = Record<keyof typeof options,boolean>
const all:Flags = {comments:true,attachments:true,members:true}
type Column = {id:string|number; name:string; cards:number; comments:number; attachments:number}
type Preview = {
  name:string; included:Flags; lanes:Column[]
  people:{id:string; name:string; role:Role|null; canInvite:boolean}[]
}
type Props = {
  board:Board|null; exporting:boolean; lane?:Lane; submit:Submit; busy:boolean; error:string
  navigate:(id:number)=>void; close:()=>void
}

function columns(board:Board):Column[] {
  const lanes = new Map(board.lanes.map(l=>[l.id,{...l,cards:0,comments:0,attachments:0}]))
  const cards = new Map<number,Column>()
  for (const card of board.cards) {
    const lane = lanes.get(card.lane)!
    lane.cards++
    lane.attachments+=card.images.length
    cards.set(card.id,lane)
  }
  for (const note of board.comments) {
    const lane = cards.get(note.card)!
    lane.comments++
    lane.attachments+=note.images.length
  }
  return [...lanes.values()]
}

export function Archive({board,exporting,lane,submit,busy,error,navigate,close}:Props) {
  const [preview,setPreview] = useState<Preview>()
  const [name,setName] = useState('')
  const [isPublic,setPublic] = useState(false)
  const [flags,setFlags] = useState(all)
  const [selected,setSelected] = useState<(number|string)[]>(lane?[lane.id]:board?.lanes.map(l=>l.id) || [])
  const [message,setMessage] = useState('')
  const [working,setWorking] = useState(false)
  const [fileName,setFileName] = useState('')
  const [progress,setProgress] = useState<number|null>(null)
  const token = useRef('')
  const cancelled = useRef(false)
  function discard() {
    if (token.current) void api('archive/discard',{token:token.current}).catch(()=>{})
    token.current=''
  }
  useEffect(()=>{
    cancelled.current=false
    return ()=>{cancelled.current=true;discard()}
  },[])

  async function pick(file:File) {
    setMessage('')
    setPreview(undefined)
    setFileName(file.name)
    discard()
    if (!file.name.toLowerCase().endsWith('.board') || !file.size || file.size>514*1024*1024) {
      setMessage('Выберите непустой файл .board размером до 514 МБ.')
      return
    }
    setProgress(0)
    try {
      const chunk = 768*1024
      for (let offset=0;offset<file.size;offset+=chunk) {
        const part = file.slice(offset,offset+chunk)
        const result = await api<{token:string;preview?:Preview}>('archive/part?offset='+offset+'&size='+file.size,part,token.current)
        token.current=result.token
        if (cancelled.current) {discard();return}
        setProgress(Math.round((offset+part.size)*100/file.size))
        if (result.preview) {
          const info=result.preview
          setPreview(info)
          setName(info.name)
          setPublic(false)
          setSelected(info.lanes.map(l=>l.id))
          setFlags({...info.included,members:!board && info.included.members})
        }
      }
    } catch(e) {discard();setMessage((e as Error).message)}
    finally {setProgress(null)}
  }

  const available=preview?.included || all
  const list=exporting ? columns(board!) : preview?.lanes || []
  const chosen=list.filter(l=>selected.includes(l.id))
  const complete=chosen.length===list.length
  const members=preview?.people.filter(p=>p.role) || []
  const counts={
    comments:chosen.reduce((n,l)=>n+l.comments,0),
    attachments:chosen.reduce((n,l)=>n+l.attachments,0),
    members:exporting?board!.members.length:members.length
  }
  const title=exporting?'Экспорт доски':board?'Импорт в доску':'Новая доска из файла'
  async function save(e:FormEvent) {
    e.preventDefault()
    setMessage('')
    const data={...flags,lanes:complete?undefined:chosen.map(l=>l.id),board:board?.id}
    if (exporting) {
      setWorking(true)
      try {await downloadBoard(data);close()}
      catch(e) {setMessage((e as Error).message)}
      finally {setWorking(false)}
    } else {
      await submit('archive/import',{...data,token:token.current,name,public:isPublic},result=>{
        token.current=''
        navigate(result.id)
      })
    }
  }

  return <Modal title={title} close={()=>{if(!busy && !working)close()}} error={message||error} wide>
    <form className="archive" onSubmit={save}>
      <fieldset disabled={busy || working}>
        {board && <div className="archive-target"><Columns3 size={18}/><strong>{board.name}</strong></div>}
        {!exporting && <label className={'archive-file'+(preview?' compact':'')}>
          <input type="file" accept=".board" aria-label="Файл доски" disabled={progress!==null}
            onChange={e=>{const file=e.target.files?.[0];e.target.value='';if(file)void pick(file)}}/>
          {progress!==null?<><LoaderCircle className="spin"/>Загрузка · {progress}%</>:preview?
            <><FileArchive/><span className="grow">{fileName}</span><small>Заменить</small></>:
            <><FileUp size={26}/><strong>Выбрать файл .board</strong><small>Архив доски или отдельных столбцов</small></>}
        </label>}
        {(exporting || preview) && <>
          {!board && <div className="archive-name">
            <label>Название доски<input required maxLength={80} value={name} onChange={e=>setName(e.target.value)}/></label>
            <label>Доступ<select value={+isPublic} onChange={e=>setPublic(e.target.value==='1')}>
              <option value="0">Приватная</option><option value="1">Публичная</option>
            </select></label>
          </div>}
          {!!list.length && <section>
            <div className="line"><h3>Столбцы и задачи</h3>
              {list.length>1 && <button className="archive-toggle" type="button" onClick={()=>setSelected(complete?[]:list.map(l=>l.id))}>
                {complete?'Снять выбор':'Выбрать все'}</button>}
            </div>
            <div className="archive-list">
              {list.map(l=><label key={l.id} className="check">
                <input type="checkbox" checked={selected.includes(l.id)}
                  onChange={e=>setSelected(e.target.checked?[...selected,l.id]:selected.filter(id=>id!==l.id))}/>
                <span className="grow">{l.name}</span><small>{l.cards}</small>
              </label>)}
            </div>
            <small>Теги задач и их цвета переносятся вместе со столбцами.</small>
          </section>}
          <section>
            <h3>Дополнительно</h3>
            <div className="archive-options">
              {(Object.keys(options) as (keyof Flags)[]).map(key=><label className="check" key={key}>
                <input type="checkbox" checked={flags[key]} disabled={!available[key]}
                  onChange={e=>setFlags({...flags,[key]:e.target.checked})}/>
                <span className="grow">{options[key]}</span><small>{available[key]?counts[key]:'Нет в файле'}</small>
              </label>)}
            </div>
            {flags.attachments && !flags.comments && <small>Изображения из комментариев попадут в галерею задачи без текста комментария.</small>}
            {!flags.members && <small>Новые задачи останутся без исполнителей.{flags.comments?' Авторы новых комментариев будут скрыты.':''}</small>}
            {flags.members && exporting && <small>В файл войдут имена, идентификаторы Telegram и права участников всей доски.</small>}
            {flags.members && !!members.length && <small>Участники из файла получат доступ ко всей доске. Проверьте их имена и права.</small>}
            {flags.members && !!members.length && <details className="archive-members">
              <summary>Кто получит доступ · {members.length}</summary>
              {members.map(p=><div key={p.id}><strong>{p.name}</strong>
                <small>{p.id.startsWith('tg:')?'Telegram ID '+p.id.slice(3)+' · ':''}{roles[p.role!]}{p.canInvite?' · Может приглашать':''}</small></div>)}
              <small>После первого входа через Telegram новые участники увидят эту доску.</small>
            </details>}
          </section>
          {!exporting && board && <p className="archive-info">Совпадающие столбцы и задачи обновятся по идентификатору. Остальные добавятся. Местные задачи и права действующих участников сохранятся.</p>}
          <div className="line archive-actions">
            <small aria-live="polite">Столбцов · {chosen.length}<br/>Задач · {chosen.reduce((n,l)=>n+l.cards,0)}</small>
            <button className="primary" disabled={(!chosen.length && !!list.length) || (!board && !name.trim())}>
              {busy || working?<><LoaderCircle className="spin"/>Подождите…</>:exporting?<><Download/>Скачать .board</>:<><Upload/>{board?'Импортировать':'Создать доску'}</>}
            </button>
          </div>
        </>}
      </fieldset>
    </form>
  </Modal>
}
