import {useState, useMemo, type CSSProperties} from 'react'
import {DndContext, DragOverlay, MouseSensor, TouchSensor, pointerWithin, useDraggable, useDroppable, useSensor, useSensors, type DragEndEvent} from '@dnd-kit/core'
import {CalendarDays, ChevronLeft, ChevronRight, Ellipsis, MessageSquare, Plus, Paperclip} from 'lucide-react'
import {dateText, day, picture, type Board, type DialogState, type Lane, type Task} from './api'
import {Avatar, Tag} from './ui'
import {useGallery} from './Images'

type Props = {
  board:Board; tasks:Task[]; show:(modal:DialogState)=>void; mode:string
  move:(card:Task,lane:number,before:number|null)=>void
}
type Context = Props & {editable:boolean; counts:Map<number,number>}

function Meta({ctx,task}:{ctx:Context;task:Task}) {
  const total = useGallery().items.get(task.id)?.length || 0
  const count = ctx.counts.get(task.id)
  const person = ctx.board.members.find(p=>p.id===task.assignee)
  const overdue = task.due && task.due<day(new Date()) && ctx.board.lanes.find(l=>l.id===task.lane)?.color!=='green'
  if (!person && !count && !task.due && !total) return null
  return <div className="meta">
    {task.due && <span className={overdue?'late':''}><CalendarDays/>{dateText(task.due)}</span>}
    {count && <span><MessageSquare/>{count}</span>}
    {total>0 && <span title="Изображения в галерее"><Paperclip/>{total}</span>}
    {person && <Avatar person={person} size={26}/>}
  </div>
}
function CardBody({ctx,task}:{ctx:Context;task:Task}) {
  const gallery = useGallery()
  return <>
    {task.images.length>0 && <button className="task-art" title={'Открыть галерею — '+task.title}
      onClick={e=>{e.stopPropagation();gallery.open(task.id,task.images[0])}}>
      <img alt="" loading="lazy" draggable="false" src={picture(ctx.board.id,task.images[0])}/>
    </button>}
    <Tag value={task.label}/>
    <button className="card-title">{task.title}</button>
    {task.description && <p>{task.description}</p>}
    <Meta ctx={ctx} task={task}/>
  </>
}
function Card({ctx,task}:{ctx:Context;task:Task}) {
  const {setNodeRef,listeners,attributes,isDragging} = useDraggable({id:task.id,disabled:!ctx.editable})
  const drop = useDroppable({id:'c'+task.id,disabled:!ctx.editable})
  return <div ref={drop.setNodeRef} className={'card-slot'+(drop.isOver&&!isDragging?' drop':'')}>
    <article ref={setNodeRef} aria-describedby={ctx.editable?attributes['aria-describedby']:undefined} {...listeners}
      className={'card'+(isDragging?' dragging':'')} onClick={()=>ctx.show({kind:'card',card:task})}>
      <CardBody ctx={ctx} task={task}/>
    </article>
  </div>
}
function Column({ctx,lane}:{ctx:Context;lane:Lane}) {
  const {setNodeRef,isOver} = useDroppable({id:'l'+lane.id,disabled:!ctx.editable})
  const group = ctx.tasks.filter(t=>t.lane===lane.id)
  const add = ()=>ctx.show({kind:'card',lane})
  return <section ref={setNodeRef} aria-label={lane.name} className={'lane'+(isOver?' over':'')}>
    <div className="lane-head">
      <span className={'dot '+lane.color}/><h3 title={lane.name}>{lane.name}</h3><span className="count">{group.length}</span>
      {ctx.editable && <div className="row end">
        <button className="icon" title={'Добавить задачу — '+lane.name} onClick={add}><Plus/></button>
        <button className="icon" title={'Настройки столбца — '+lane.name} onClick={()=>ctx.show({kind:'lane',lane})}><Ellipsis/></button>
      </div>}
    </div>
    {group.map(task=><Card ctx={ctx} task={task} key={task.id}/>)}
    {ctx.editable && <button className="add-task" onClick={add}><Plus/>Добавить задачу</button>}
  </section>
}
function Kanban({ctx}:{ctx:Context}) {
  const [active,setActive] = useState<Task>()
  const sensors = useSensors(useSensor(MouseSensor,{activationConstraint:{distance:6}}),
    useSensor(TouchSensor,{activationConstraint:{delay:230,tolerance:7}}))
  const {board,show,move,editable} = ctx
  function end(e:DragEndEvent) {
    setActive(undefined)
    if (!active || !e.over) return
    const to = String(e.over.id)
    const target = board.cards.find(c=>to==='c'+c.id)
    if (target?.id===active.id) return
    const lane = target?.lane ?? Number(to.slice(1))
    let before = target?.id ?? null
    if (target && e.active.rect.current.translated) {
      const r = e.over.rect
      const pointer = (e.activatorEvent as MouseEvent).clientY ?? (e.activatorEvent as TouchEvent).touches[0].clientY
      if (pointer+e.delta.y > r.top+r.height/2) {
        const group = board.cards.filter(c=>c.lane===lane && c.id!==active.id)
        before = group[group.findIndex(c=>c.id===target.id)+1]?.id ?? null
      }
    }
    move(active,lane,before)
  }
  return <DndContext sensors={sensors} collisionDetection={args=>{
    const hits=pointerWithin(args)
    const card=hits.find(h=>String(h.id).startsWith('c'))
    return card?[card]:hits
  }} onDragStart={e=>setActive(board.cards.find(c=>c.id===e.active.id))} onDragCancel={()=>setActive(undefined)} onDragEnd={end}>
    <div className="columns" style={{'--lanes':Math.min(4,board.lanes.length || 1)} as CSSProperties}>
      {board.lanes.map(l=><Column ctx={ctx} lane={l} key={l.id}/>)}
      {editable && <button className="add-lane soft" onClick={()=>show({kind:'lane'})}><Plus/>Добавить столбец</button>}
    </div>
    <DragOverlay dropAnimation={null}>{active && <div className="card floating"><CardBody ctx={ctx} task={active}/></div>}</DragOverlay>
  </DndContext>
}

function Calendar({ctx}:{ctx:Context}) {
  const [month,setMonth] = useState(()=>new Date())
  const d = (date:number,offset=0)=>new Date(month.getFullYear(),month.getMonth()+offset,date)
  const start = (d(1).getDay()+6)%7
  const days = Array.from({length:Math.ceil((start+d(0,1).getDate())/7)*7},(_,i)=>d(i+1-start))
  return <div className="calendar">
    <div className="row">
      <button className="icon" title="Предыдущий месяц" onClick={()=>setMonth(d(1,-1))}><ChevronLeft/></button>
      <h3>{month.toLocaleDateString('ru',{month:'long',year:'numeric'})}</h3>
      <button className="icon" title="Следующий месяц" onClick={()=>setMonth(d(1,1))}><ChevronRight/></button>
      <button className="soft end" onClick={()=>setMonth(new Date())}>Сегодня</button>
    </div>
    <div className="calendar-body">
      {['Пн','Вт','Ср','Чт','Пт','Сб','Вс'].map(x=><strong key={x}>{x}</strong>)}
      {days.map(date=><div key={day(date)} className={date.getMonth()!==month.getMonth()?'outside':''}>
        <button className={'day '+(day(new Date())===day(date)?'today':'')} disabled={!ctx.editable || !ctx.board.lanes.length}
          title="Добавить задачу на эту дату" onClick={()=>ctx.show({kind:'card',due:day(date)})}>{date.getDate()}</button>
        {ctx.tasks.filter(c=>c.due===day(date)).map(c=><button key={c.id} className="event" title={c.title} onClick={()=>ctx.show({kind:'card',card:c})}>{c.title}</button>)}
      </div>)}
    </div>
    <small>Задач без срока · {ctx.tasks.filter(c=>!c.due).length}</small>
  </div>
}
export function Views(props:Props) {
  const {board,tasks,show,mode} = props
  const counts=useMemo(()=>{
    const map=new Map<number,number>()
    for(const c of board.comments) map.set(c.card,(map.get(c.card)||0)+1)
    return map
  },[board.comments])
  const ctx = {...props,counts,editable:board.role==='editor'}
  if (mode==='Календарь') return <Calendar ctx={ctx}/>
  if (mode==='Список') return <div className="list">
    {board.lanes.map(l=><section key={l.id}>
      <h3><span className={'dot '+l.color}/>{l.name}{ctx.editable && <button className="icon" title="Добавить задачу" onClick={()=>show({kind:'card',lane:l})}><Plus/></button>}</h3>
      {tasks.filter(t=>t.lane===l.id).map(t=><button key={t.id} className="list-task" onClick={()=>show({kind:'card',card:t})}>
        <span className="grow">{t.title}</span><Tag value={t.label}/><Meta ctx={ctx} task={t}/>
      </button>)}
    </section>)}
  </div>
  return <Kanban ctx={ctx}/>
}
