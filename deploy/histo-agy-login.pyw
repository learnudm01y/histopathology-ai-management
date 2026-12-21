"""Manual Google sign-in for HCMA. No credentials written to disk."""
import tkinter as tk
from tkinter import ttk
from urllib.parse import urlsplit,parse_qs
import time,threading,subprocess,queue,re
messages=queue.Queue()
def connect():
    global active, link, verify
    link=None
    verify=None
    verifyBtn.config(state='disabled')
    start.config(state='disabled')
    state.set("Connecting to HCMA over SSH...")
    def worker():
        try:
            p=subprocess.Popen(['ssh.exe','-T','-o','BatchMode=yes','-o','ConnectTimeout=12','histopathology-link','/usr/local/sbin/histo-agy-login'], stdin=subprocess.PIPE,stdout=subprocess.PIPE,stderr=subprocess.STDOUT,creationflags=subprocess.CREATE_NO_WINDOW)
            messages.put(('active',p))
            sent_url=False
            verification=False
            for line in p.stdout:
                if b'verification' in line.lower() or b'verify your account' in line.lower():
                    verification=True
                    messages.put(('check',None))
                for m in re.finditer(rb'https://[^\s\x1b<>"\x27]+',line):
                    u=m.group().decode('ascii').rstrip('.,)')
                    h=urlsplit(u).hostname or ''
                    if not sent_url and h=='accounts.google.com':
                        messages.put(('link',u))
                        sent_url=True
                    elif sent_url and (h=='google.com' or h.endswith('.google.com') or h in ['g.co','goo.gle','antigravity.google','support.google.com']):
                        messages.put(('verify',u))
                        verification=True
            ok=p.wait()==0
            messages.put(('done',True if ok else 'verification' if verification else False))
        except Exception:
            messages.put(('done',False))
    threading.Thread(target=worker,daemon=True).start()

def copy_link():
    if link:
        root.clipboard_clear()
        root.clipboard_append(link)
        state.set("Link copied. Paste it into your browser address bar and press Enter.")
        code.focus_set()

def copy_verify():
    if verify:
        root.clipboard_clear()
        root.clipboard_append(verify)
        state.set('Verification link copied. Open it in the browser with the same Google account. Then get a NEW login link.')
def submit(*args):
    if not active or active.poll() is not None or send['state']=='disabled': return
    text=code.get().strip()
    if text.startswith(('https://','http://')):
        text=parse_qs(urlsplit(text).query).get('code',[''])[0]
    if not re.fullmatch(r'4/[A-Za-z0-9._~-]{20,300}',text):
        state.set('Paste the new Google code in full. It starts with 4/.')
        return
    code.delete(0,'end')
    code.config(state='disabled')
    send.config(state='disabled')
    copy.config(state='disabled')
    state.set("Checking Google sign-in and available models...")
    try:
        active.stdin.write(text.encode('ascii')+b'\n')
        active.stdin.flush()
    except OSError:
        state.set("Session expired. Request a new link.")
def refresh():
    global active,link,verify
    while not messages.empty():
        kind,value=messages.get()
        if kind=='active': active=value
        elif kind=='link':
            link=value
            copy.config(state='normal')
            code.config(state='normal')
            send.config(state='normal')
            state.set('Ready. Use the new Google link for this window only.')
        elif kind=='check':
            state.set('Google requires additional account verification.')
        elif kind=='verify':
            verify=value
            verifyBtn.config(state='normal')
            state.set('Copy the verification link below and open it with the same Google account.')
        elif kind=='done':
            code.config(state='normal')
            code.delete(0,'end')
            for w in [code,send,copy]: w.config(state='disabled')
            active=None
            link=None
            if value=='verification':
                if verify:
                    state.set('Google requires verification. Click Copy verification link and open it in your browser. After verification click Get new link.')
                else:
                    state.set('Google requires verification. No verification link was returned. Check your Google account or try another eligible account.')
                start.config(state='normal')
            elif value:
                state.set('Connected. Refresh your analysis page to select Gemini.')
                start.config(text='Close',command=root.destroy,state='normal')
            else:
                state.set('Sign-in incomplete or expired. Request a new link and try again.')
                start.config(state='normal')
    root.after(150,refresh)
def close():
    if active and active.stdin:
        try: active.stdin.close()
        except OSError: pass
    root.destroy()
root=tk.Tk()
root.title('HCMA | Google verification')
root.configure(bg='white')
root.resizable(False,False)
root.option_add('*Font',('Segoe UI',11))
frame=tk.Frame(root,padx=28,pady=22,bg='white')
frame.pack()
def label(title,**kwargs):
    tk.Label(frame,text=title,bg='white',fg='#14344b',**kwargs).pack(anchor='w',pady=6)
label('HCMA-AI V3   /   Diagnostic v4', font=('Segoe UI',17,'bold'))
label('1. Copy this link and open it in your browser. Sign in with Google.')
copy=ttk.Button(frame,text='Copy Google link',command=copy_link,state='disabled')
copy.pack(anchor='w',ipady=5)
label('2. Paste the NEW code from Google below using Ctrl+V.')
code=ttk.Entry(frame,show='*',width=65,state='disabled')
code.pack(fill='x',ipady=5)
code.bind('<Return>', submit)
buttons=tk.Frame(frame,bg='white')
buttons.pack(fill='x',pady=12)
send=ttk.Button(buttons,text='Connect Google',command=submit,state='disabled')
send.pack(side='left',ipady=5)
start=ttk.Button(buttons,text='Get new link',command=connect)
start.pack(side='right',ipady=5)
state=tk.StringVar()
tk.Label(frame,textvariable=state,fg='#075943',bg='#e9f8ef',padx=10,pady=10,wraplength=500).pack(fill='x')
label('The code goes to Antigravity on your server via SSH. Do not share it in chat.',font=('Segoe UI',9))
verifyBtn=ttk.Button(frame,text='Copy verification link',command=copy_verify,state='disabled')
verifyBtn.pack(anchor='w',ipady=5)
active=link=verify=None
root.protocol('WM_DELETE_WINDOW',close)
root.after(50,connect)
root.after(100,refresh)
root.mainloop()
