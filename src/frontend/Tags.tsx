import {useState, type CSSProperties} from 'react'
import {Check, Palette, Pencil, Plus, Trash2} from 'lucide-react'
import type {Board, BoardTag, Submit} from './api'

const palette = [
  ['Красный','#df3e43'],['Оранжевый','#e76a29'],['Жёлтый','#ecae1c'],['Зелёный','#319757'],
  ['Бирюзовый','#11988d'],['Синий','#3672cb'],['Фиолетовый','#8652c9'],['Розовый','#d34584'],['Серый','#667289']
]

function badgeStyle(color:string) {
  return {'--tag-color':color} as CSSProperties
}

export function Tag({tag}:{tag:Pick<BoardTag,'name'|'color'>}) {
  return <span className="tag" style={badgeStyle(tag.color)}>{tag.name}</span>
}

export function TaskTags({tags,ids}:{tags:BoardTag[];ids:number[]}) {
  if (!ids.length) return null
  return <span className="task-tags">{tags.filter(tag=>ids.includes(tag.id)).map(tag=><Tag key={tag.id} tag={tag}/>)}</span>
}

export function TagChoices({tags,ids,onChange}:{tags:BoardTag[];ids:number[];onChange:(ids:number[])=>void}) {
  return <div className="tag-choices" role="group" aria-label="Теги">
    {tags.map(tag=>{
      const checked=ids.includes(tag.id)
      return <button type="button" className="tag tag-choice" key={tag.id} style={badgeStyle(tag.color)}
        role="checkbox" aria-checked={checked} aria-label={tag.name}
        onClick={()=>onChange(checked?ids.filter(id=>id!==tag.id):[...ids,tag.id])}>
        {checked && <Check size={14}/>}{tag.name}
      </button>
    })}
  </div>
}

type EditorProps = {tag?:BoardTag;change:Submit;cancel:()=>void;saved:(id:number)=>void}
function TagEditor({tag,change,cancel,saved}:EditorProps) {
  const [name,setName] = useState(tag?.name || '')
  const [color,setColor] = useState(tag?.color || palette[0][1])
  function save() {
    if (name.trim()) void change(tag?'edit-tag':'add-tag',{tag:tag?.id,name:name.trim(),color},res=>saved(res.id))
  }
  return <div className="tag-editor">
    <label>Название тега<input autoFocus maxLength={40} placeholder="Например, Срочно" value={name}
      onChange={e=>setName(e.target.value)} onKeyDown={e=>{if(e.key==='Enter'){e.preventDefault();save()}}}/></label>
    <div role="group" aria-label="Цвет тега" className="tag-palette">
      {palette.map(([title,value])=><button type="button" key={value} title={title} aria-label={title} aria-pressed={color===value}
        style={{background:value}} onClick={()=>setColor(value)}>{color===value && <Check size={16}/>}</button>)}
      <label title="Свой цвет" className="custom-color" style={badgeStyle(color)}>
        <Palette size={16}/><input aria-label="Свой цвет" type="color" value={color} onChange={e=>setColor(e.target.value)}/>
      </label>
    </div>
    <div className="tag-save">
      <Tag tag={{name:name.trim() || 'Новый тег',color}}/>
      <button type="button" className="soft end" onClick={cancel}>Отмена</button>
      <button type="button" className="primary" onClick={save} disabled={!name.trim()}>{tag?'Сохранить тег':'Создать тег'}</button>
    </div>
  </div>
}

export function TaskTagPicker({tags,ids,onChange,change}:{tags:BoardTag[];ids:number[];onChange:(ids:number[])=>void;change:Submit}) {
  const [creating,setCreating] = useState(false)
  return <div className="task-tag-picker">
    <div className="line"><strong>Теги</strong>
      {!creating && <button className="tag-add" type="button" onClick={()=>setCreating(true)}><Plus/>Новый тег</button>}
    </div>
    {!!tags.length && <TagChoices tags={tags} ids={ids} onChange={onChange}/>}
    {creating && <TagEditor change={change} cancel={()=>setCreating(false)} saved={id=>{
      onChange([...ids,id]);setCreating(false)
    }}/>}
  </div>
}

export function TagManager({board,change}:{board:Board;change:Submit}) {
  const [editing,setEditing] = useState<BoardTag|null|undefined>()
  const closeEditor=()=>setEditing(undefined)
  return <>
    {editing===undefined
      ? <button className="primary" onClick={()=>setEditing(null)}><Plus/>Новый тег</button>
      : <TagEditor key={editing?.id || 0} tag={editing || undefined} change={change} cancel={closeEditor} saved={closeEditor}/>}
    <div className="tag-directory">
      {board.tags.map(tag=>{
        const count=board.cards.filter(c=>c.tags.includes(tag.id)).length
        return <div className="line" key={tag.id}>
          <Tag tag={tag}/>
          <small className="end" title="Количество задач">{count}</small>
          <button type="button" className="icon" title={'Изменить тег — '+tag.name} onClick={()=>setEditing(tag)}><Pencil/></button>
          <button type="button" className="icon danger" title={'Удалить тег — '+tag.name} onClick={()=>{
            if(confirm('Удалить тег «'+tag.name+'» с доски и со всех задач? Задачи сохранятся.')) {
              void change('delete-tag',{tag:tag.id},()=>{if(editing?.id===tag.id)closeEditor()})
            }
          }}><Trash2/></button>
        </div>
      })}
      {!board.tags.length && <small>Пока нет тегов. Создайте первый тег для этой доски.</small>}
    </div>
  </>
}
