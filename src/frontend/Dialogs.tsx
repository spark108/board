import {useEffect, useRef, useState, type FormEvent, type ReactNode} from 'react'
import {ArrowLeft, ArrowRight, Check, ChevronRight, CirclePlus, Download, FileUp, Globe2, Link2, LockKeyhole, LogOut, MessageSquare, Plus, Send, Trash2, UserPlus, X} from 'lucide-react'
import {colors, demoPeople, link, roles, type Board, type DialogState, type Directory, type Lane, type Person, type Role, type Submit, type Task} from './api'
import {Avatar, CopyButton, Modal, ThemeToggle} from './ui'
import {TagManager, TaskTagPicker, TaskTags} from './Tags'
import {Gallery, Upload, useImageDrop, usePictures, useTaskDropGuard, withImages} from './Images'
import {Archive} from './Archive'

type Props = {
  modal:DialogState; me:Person; board:Board|null; directory:Directory; error:string; busy:boolean
  show:(s:DialogState)=>void; close:()=>void; navigate:(id:number)=>void; submit:Submit; logout:()=>void
  invite?:string; switchDemo?:(id:number)=>void
}

function RoleSelect({value,change,label='Права доступа'}:{value:Role;change:(r:Role)=>void;label?:string}) {
  return <select aria-label={label} value={value} onChange={e=>change(e.target.value as Role)}>
    <option value="viewer">Только чтение</option><option value="editor">Редактирование</option>
  </select>
}

function Share({board,change,isOwner:owner}:{board:Board;change:Submit;isOwner:boolean}) {
  const [role,setRole] = useState<Role>('viewer')
  const [tg,setTg] = useState('')
  const [url,setUrl] = useState('')
  return <>
    {(owner || !!board.can_invite) && <>
      {board.role==='editor' ? <label>Права новых участников<RoleSelect value={role} change={r=>{setRole(r);setUrl('')}}/></label> : <strong>Права новых участников · Только чтение</strong>}
      <form className="row" onSubmit={e=>{e.preventDefault();change('invite',{telegram:tg,role},()=>setTg(''))}}>
        <input aria-label="Telegram ID" inputMode="numeric" pattern="[0-9]+" required placeholder="Telegram ID участника" value={tg} onChange={e=>setTg(e.target.value)}/>
        <button className="primary"><UserPlus/>Пригласить</button>
      </form>
      <small>Участник найдёт свой Telegram ID в профиле на сайте. Приглашение появится в разделе «Приглашения».</small>
      {url ? <div className="row"><input aria-label="Ссылка для приглашения" readOnly value={url} onFocus={e=>e.target.select()}/><CopyButton value={url}/></div> :
        <button className="soft" onClick={()=>change('link',{role},value=>setUrl(link('join/'+value.token)))}><Link2/>Создать ссылку на 7 дней</button>}
      <small>Любой вошедший по этой ссылке сможет вступить с выбранными правами. Права действующих участников сохранятся.</small>
    </>}
    <h3>Участники · {board.members.length}</h3>
    {board.members.map(p=><div key={p.id} className="row member">
      <Avatar person={p} size={32}/><div className="grow">{p.name}
        {!!p.phantom && <small>Ожидает входа</small>}
        {owner && p.id!==board.owner && <label className="check"><input type="checkbox" checked={!!p.can_invite}
          aria-label={'Может приглашать — '+p.name}
          onChange={e=>change('delegate',{user:p.id,allow:e.target.checked})}/>Может приглашать</label>}
      </div>
      {p.id===board.owner ? <small>Владелец</small> : owner ? <>
        <RoleSelect value={p.role!} label={'Права — '+p.name} change={r=>change('role',{user:p.id,role:r})}/>
        <button className="icon danger" title="Исключить участника" onClick={()=>confirm('Исключить участника '+p.name+'?')&&change('remove',{user:p.id})}><X/></button>
      </> : <small>{roles[p.role!]}</small>}
    </div>)}
    {owner && <small>При отключении права приглашать все активные приглашения этого участника будут отозваны.</small>}
    {board.invites.length>0 && <h3>Активные приглашения</h3>}
    {board.invites.map(inv=><div className="line" key={inv.id}>
      <div>{inv.name || 'Ссылка №'+inv.id}<small>{inv.sender} · {roles[inv.role]} · до {new Date(inv.expires*1000).toLocaleDateString('ru')}</small></div>
      <button className="soft danger" onClick={()=>change('revoke',{invite:inv.id},()=>setUrl(''))}>Отозвать</button>
    </div>)}
  </>
}

function TaskForm({board,modal,change,close,busy}:{board:Board;modal:DialogState;change:Submit;close:()=>void;busy:boolean}) {
  const initial = modal.card
  const card = board.cards.find(c=>c.id===initial?.id)
  const [draft,setDraft] = useState<Task>(initial || {
    title:'',description:'',lane:modal.lane?.id ?? board.lanes[0]?.id,assignee:null,tags:[],due:modal.due || null,id:0,version:0,images:[]
  })
  const [editing,setEditing] = useState(!initial)
  const [body,setBody] = useState('')
  const taskImages=usePictures()
  const noteImages=usePictures()
  useTaskDropGuard()
  const commentDrop=useImageDrop(noteImages)
  const canSend = !busy && !noteImages.loading && !!(body.trim() || noteImages.files.length)
  const canEdit = board.role==='editor'
  const comments = board.comments.filter(c=>c.card===initial?.id)
  const bottom = useRef<HTMLDivElement>(null)
  useEffect(()=>{
    if (bottom.current) bottom.current.scrollTop = bottom.current.scrollHeight
  },[comments.length,editing])
  if (initial && !card) return <p>Эта задача была удалена.</p>
  const person = board.members.find(p=>p.id===card?.assignee)
  const patch = (data:Partial<Task>)=>setDraft({...draft,...data})
  if (editing && canEdit) return <form onPaste={e=>taskImages.add(Array.from(e.clipboardData.files),draft.images.length)} onSubmit={e=>{
    e.preventDefault()
    if (!taskImages.loading) change(initial?'edit-card':'add-card',withImages({...draft,card:draft.id},taskImages.files),close)
  }}>
    <label>Название задачи<input data-focus required maxLength={160} value={draft.title} placeholder="Что нужно сделать?" onChange={e=>patch({title:e.target.value})}/></label>
    <label>Описание<textarea rows={3} maxLength={6000} placeholder="Добавьте подробности" value={draft.description} onChange={e=>patch({description:e.target.value})}/></label>
    <div className="fields">
      <label>Столбец<select value={draft.lane} onChange={e=>patch({lane:+e.target.value})}>{board.lanes.map(l=><option key={l.id} value={l.id}>{l.name}</option>)}</select></label>
      <label>Исполнитель<select value={draft.assignee || ''} onChange={e=>patch({assignee:+e.target.value || null})}><option value="">Не назначен</option>
        {board.members.map(p=><option key={p.id} value={p.id}>{p.name}{p.phantom?' · Ожидает входа':''}</option>)}
      </select></label>
      <label>Срок<input type="date" value={draft.due || ''} onChange={e=>patch({due:e.target.value || null})}/></label>
    </div>
    <TaskTagPicker tags={board.tags} ids={draft.tags} onChange={tags=>patch({tags})} change={change}/>
    <Upload state={taskImages} label="Изображения задачи" board={board.id} ids={draft.images} keep={images=>patch({images})}/>
    <small>Первое изображение задачи станет обложкой карточки.</small>
    <div className="line actions">
      {initial && <button className="icon danger" type="button" title="Удалить задачу" onClick={()=>confirm('Удалить задачу и комментарии?')&&change('delete-card',{card:draft.id,version:draft.version},close)}><Trash2/></button>}
      <button className="primary" disabled={busy || taskImages.loading || !draft.title.trim()}>{initial?'Сохранить':'Создать задачу'}</button>
    </div>
  </form>
  if (!card) return <p>У вас больше нет прав на создание задач.</p>
  return <>
    <div className="row"><small>{board.lanes.find(l=>l.id===card.lane)?.name}</small>
      {canEdit && <button className="soft end" onClick={()=>{setDraft(card);setEditing(true)}}>Изменить</button>}
    </div>
    <TaskTags tags={board.tags} ids={card.tags}/>
    <h2>{card.title}</h2>
    {card.description && <p className="pre">{card.description}</p>}
    <Gallery board={board.id} card={card.id}/>
    <div className="line">
      <div className="row">{person && <><Avatar person={person}/>{person.name}{!!person.phantom && <small>Ожидает входа</small>}</>}</div>
      {card.due && <small>До {new Date(card.due+'T12:00').toLocaleDateString('ru')}</small>}
    </div>
    <h3><MessageSquare/>Комментарии · {comments.length}</h3>
    <div className="comments" ref={bottom}>
      {comments.length===0 && <small>Комментариев пока нет</small>}
      {comments.map(c=><div className="note" key={c.id}><Avatar person={c} size={32}/><div>
        <strong>{c.name}</strong> <time>{c.phantom?'Ожидает входа · ':''}{new Date(c.created*1000).toLocaleString('ru',{day:'numeric',month:'short',hour:'2-digit',minute:'2-digit'})}</time>
        <p className="pre">{c.body}</p><Gallery board={board.id} card={card.id} ids={c.images}/></div></div>)}
    </div>
    {canEdit && <form className="comment-box" onPaste={e=>noteImages.add(Array.from(e.clipboardData.files),0)} onSubmit={e=>{
      e.preventDefault()
      if(canSend)change('comment',withImages({card:card.id,body},noteImages.files),()=>{setBody('');noteImages.setFiles([]);noteImages.setError('')})
    }}>
      <div className="row"><textarea {...commentDrop} rows={2} placeholder="Написать комментарий…" value={body} maxLength={4000} onChange={e=>setBody(e.target.value)}
        onKeyDown={e=>{if(e.key==='Enter'&&!e.shiftKey&&!e.nativeEvent.isComposing){e.preventDefault(); if(canSend)e.currentTarget.form?.requestSubmit()}}}/>
      <button className="primary" disabled={!canSend} aria-label="Отправить комментарий"><Send/></button></div>
      <Upload state={noteImages} board={board.id} label="Изображения комментария"/>
    </form>}
  </>
}

function LaneForm({lane,lanes,change,close,download}:{lane?:Lane;lanes:Lane[];change:Submit;close:()=>void;download?:()=>void}) {
  const [color,setColor] = useState(lane?.color || 'slate')
  const [target,setTarget] = useState(lane?.id)
  const index = lanes.findIndex(l=>l.id===target)
  return <form onSubmit={e=>{
    e.preventDefault()
    change(lane?'edit-lane':'add-lane',{
      lane:lane?.id,name:new FormData(e.currentTarget).get('name'),color,
      target:target!==lane?.id ? target : undefined
    },close)
  }}>
    <label>Название столбца<input data-focus name="name" required maxLength={50} defaultValue={lane?.name}/></label>
    <div className="row">{colors.map((c,i)=><button key={c} type="button" className={'color '+c} aria-pressed={c===color}
      aria-label={['Серый','Синий','Оранжевый','Зелёный','Фиолетовый','Розовый'][i]} onClick={()=>setColor(c)}>{c===color && <Check/>}</button>)}</div>
    {lane && lanes.length>1 && index>=0 && <div className="line lane-position" role="group" aria-label="Положение столбца">
      <button className="soft" type="button" disabled={index===0} onClick={()=>setTarget(lanes[index-1].id)}><ArrowLeft/>Влево</button>
      <span aria-live="polite">{index+1} из {lanes.length}</span>
      <button className="soft" type="button" disabled={index===lanes.length-1} onClick={()=>setTarget(lanes[index+1].id)}>Вправо<ArrowRight/></button>
    </div>}
    {lane && download && <button type="button" className="soft" onClick={download}><Download/>Экспортировать столбец</button>}
    <div className="line actions">
      {lane && <button className="icon danger" type="button" title="Удалить столбец" onClick={()=>confirm('Удалить столбец?') && change('delete-lane',{lane:lane.id},close)}><Trash2/></button>}
      <button className="primary">{lane?'Сохранить':'Создать столбец'}</button>
    </div>
  </form>
}

export function Dialogs({modal,me,board,directory,error,busy,show,close,navigate,submit,logout,invite,switchDemo}:Props) {
  const [term,setTerm] = useState('')
  const [access,setAccess] = useState(modal.kind==='settings' && !!board?.public)
  const change:Submit = (action,data,cb)=>submit('boards/'+board!.id+'/'+action,data,cb)
  const dialog = (title:string,body:ReactNode,wide=false)=><Modal title={title} close={close} error={error} wide={wide}>
    <fieldset disabled={busy}>{body}</fieldset>
  </Modal>
  function saveBoard(e:FormEvent<HTMLFormElement>) {
    e.preventDefault()
    const data = {name:new FormData(e.currentTarget).get('name'), public:access}
    if(modal.kind==='create') submit('boards',data,res=>navigate(res.id))
    else change('settings',data,close)
  }
  switch(modal.kind) {
    case 'directory':
      return dialog('Доски',<>
        <input data-focus type="search" placeholder="Найти доску" value={term} onChange={e=>setTerm(e.target.value)}/>
        {['Мои доски','Публичные доски'].map((name,i)=>{
          const list = directory.boards.filter(b=>(i ? !b.member : !!b.member) && b.name.toLowerCase().includes(term.toLowerCase()))
          return <div key={name}><h3>{name}</h3>
            {list.map(b=><button key={b.id} className={'choice '+(b.id===board?.id?'selected':'')} onClick={()=>navigate(b.id)}>
              {b.public?<Globe2/>:<LockKeyhole/>}<span className="grow">{b.name}</span>
              <small>{b.owner===me.id?'Владелец':roles[b.role || 'viewer']}</small><ChevronRight/>
            </button>)}
            {!list.length && <small>{term?'Нет совпадений':'Пока нет досок'}</small>}
          </div>
        })}
        <button className="primary" onClick={()=>show({kind:'create'})}><Plus/>Создать доску</button>
      </>)
    case 'from-file':
    case 'import':
    case 'export':
      if (modal.kind!=='from-file' && board?.owner!==me.id) return null
      return <Archive board={modal.kind==='from-file'?null:board} exporting={modal.kind==='export'} lane={modal.lane}
        busy={busy} submit={submit} navigate={navigate} close={close} error={error}/>
    case 'settings':
    case 'create': {
      const edit = modal.kind==='settings'
      return dialog(edit?'Настройки доски':'Новая доска',<form onSubmit={saveBoard}>
        {!edit && <button type="button" className="soft" onClick={()=>show({kind:'from-file'})}><FileUp/>Создать из файла .board</button>}
        <label>Название доски<input data-focus name="name" maxLength={80} required defaultValue={edit?board?.name:''} placeholder="Например, Запуск продукта"/></label>
        <div>{['Приватная','Публичная'].map((title,i)=><button type="button" key={title} className={'choice visibility '+(access===!!i?'selected':'')} onClick={()=>setAccess(!!i)}>
          {i?<Globe2/>:<LockKeyhole/>}<div className="grow">{title}<small>{i?'Смотреть могут все вошедшие пользователи':'Доступ только по приглашению'}</small></div>
          {access===!!i && <Check/>}
        </button>)}</div>
        <div className="line actions">
          {edit && <button type="button" className="icon danger" title="Удалить доску" onClick={()=>confirm('Удалить доску «'+board?.name+'» и все её задачи без возможности восстановления?') && change('delete-board',{},()=>navigate(0))}><Trash2/></button>}
          <button className="primary">{edit?'Сохранить':'Создать доску'}</button>
        </div>
      </form>)
    }
    case 'inbox':
      return dialog('Приглашения',<>
        {!directory.invitations.length && <p>Новых приглашений нет.</p>}
        {directory.invitations.map(inv=><div className="invite" key={inv.id}>
          <strong>{inv.name}</strong><small>{inv.sender} · {roles[inv.role]}</small>
          <div className="row"><button className="primary" onClick={()=>submit('invitations/join',{invite:inv.id},r=>navigate(r.id))}>Принять</button>
            <button className="soft" onClick={()=>submit('invitations/decline',{invite:inv.id})}>Отклонить</button></div>
        </div>)}
      </>)
    case 'join': return dialog('Приглашение на доску',<>
      <p>После вступления другие участники будут видеть ваше имя и аватар.</p>
      <button className="primary" onClick={()=>submit('invitations/join',{token:invite},res=>navigate(res.id))}><CirclePlus/>Присоединиться</button>
    </>)
    case 'profile': return dialog('Профиль',<>
      <div className="row"><Avatar person={me} size={50}/><div><h3>{me.name}</h3><small>Telegram ID · {me.telegram_id || 'нет данных'}</small></div></div>
      {me.telegram_id && <CopyButton value={me.telegram_id} label="Скопировать Telegram ID"/>}
      <ThemeToggle labelled/>
      {switchDemo && <label>Сменить демопрофиль<select value={me.id} onChange={e=>switchDemo(+e.target.value)}>
        {demoPeople.map((name,i)=><option value={i+1} key={i}>{name} · {10001+i}</option>)}
      </select></label>}
      <button className="soft danger" onClick={logout}><LogOut/>Выйти</button>
    </>)
    case 'tags': return board?.role==='editor' && dialog('Теги доски',<TagManager board={board} change={change}/>,true)
    case 'share': return board && dialog(board.owner===me.id || board.can_invite?'Участники и приглашения':'Участники',<Share board={board} change={change} isOwner={board.owner===me.id}/>)
    case 'lane': return board?.role==='editor' && dialog(modal.lane?'Настройки столбца':'Новый столбец',<LaneForm lane={modal.lane} lanes={board.lanes} change={change} close={close}
      download={board.owner===me.id?()=>show({kind:'export',lane:modal.lane}):undefined}/>)
    case 'card': return board && dialog(modal.card?'Задача':'Новая задача',<TaskForm board={board} modal={modal} change={change} close={close} busy={busy}/>,true)
  }
}
