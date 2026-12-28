export type Role = 'viewer' | 'editor'
export type Person = {id:number; name:string; photo:string|null; role?:Role; telegram_id?:string; can_invite?:number}
export type Session = {me:Person|null; csrf:string; nonce:string; clientId:string; demo:boolean}
export type Info = {id:number; name:string; member:number; public:number; owner:number; favorite:number; role:Role|null; can_invite:number|null}
export type Directory = {boards:Info[]; invitations:{id:number; name:string; sender:string; role:Role}[]}
export type Lane = {id:number; name:string; color:string}
export type Task = {id:number; lane:number; title:string; description:string; assignee:number|null; due:string|null; label:string; cover:string; version:number; images:number[]}
export type Note = {id:number; card:number; author:number; name:string; photo:string|null; body:string; created:number; images:number[]}
export type Board = Info & {members:Person[]; lanes:Lane[]; cards:Task[]; comments:Note[]; invites:{id:number; name:string|null; expires:number; role:Role; sender:string}[]}
export type DialogState = {kind:'directory'|'settings'|'create'|'share'|'inbox'|'join'|'profile'|'card'|'lane'; lane?:Lane; card?:Task; due?:string}
export type Submit = (path:string, data:object, onSuccess?:(value:{id:number;token:string})=>void) => Promise<void>
export const labels = ['Дизайн','Разработка','Маркетинг','Контент','Аналитика','Команда','Исследование']
export const colors = ['slate','blue','orange','green','violet','pink']
export const roles = {viewer:'Только чтение', editor:'Редактирование'}
export const demoPeople = ['Алексей Орлов','Анна Ким','Иван Смирнов','Мария Соколова','Олег Миронов','Лиза Петрова']
export const covers = ['sun','wave','forest']
export const day = (date:Date) => [date.getFullYear(),String(date.getMonth()+1).padStart(2,'0'),String(date.getDate()).padStart(2,'0')].join('-')
export const dateText = (date:string) => new Date(date+'T12:00').toLocaleDateString('ru', {day:'numeric', month:'short'}).replace('.','')
export const link = (part:string) => new URL('#'+part, document.baseURI).href
export const picture = (board:number,id:number) => 'api/boards/'+board+'/images/'+id
export const demoHash = () => /^#demo=([a-f0-9]{48})$/.exec(location.hash)?.[1]
export const inviteHash = () => /^#join\/([a-f0-9]{64})$/.exec(location.hash)?.[1]
export const boardHash = () => Number(/^#board\/(\d+)$/.exec(location.hash)?.[1]) || 0

export class ApiError extends Error {
  constructor(public status:number, message:string) { super(message) }
}
let csrf = ''
export async function api<T>(path:string, data?:object):Promise<T> {
  const r = await fetch('api/'+path, data instanceof FormData ? {
    method:'POST', headers:{'X-CSRF-Token':csrf}, body:data
  } : data ? {
    method:'POST', headers:{'Content-Type':'application/json','X-CSRF-Token':csrf}, body:JSON.stringify(data)
  } : {cache:'no-store'})
  const json = await r.json().catch(() => { throw new Error('Сервер не вернул данные. Проверьте подключение.') })
  if (!r.ok) throw new ApiError(r.status, json.error || 'Ошибка запроса')
  if (json.csrf) csrf = json.csrf
  return json
}
