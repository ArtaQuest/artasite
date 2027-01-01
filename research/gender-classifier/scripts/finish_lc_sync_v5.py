#!/usr/bin/env python3
"""After the already-running v5 driver finishes, publish v5 and reload the fixed driver while idle."""
import csv, os, signal, struct, subprocess, sys, time
from pathlib import Path

W=Path("/workspace/gender_fb")
PID=608885

def alive(pid):
 try:
  cmd=Path(f"/proc/{pid}/cmdline").read_bytes()
  return b"learning_curve_driver.py" in cmd
 except FileNotFoundError:
  return False

def remaining_sleep(pid):
 try:
  f=Path(f"/proc/{pid}/syscall").read_text().split()
  if f[0]!="230":return 0
  with open(f"/proc/{pid}/mem","rb",0) as m:
   m.seek(int(f[3],16))
   sec,nsec=struct.unpack("qq",m.read(16))
  t=sec+nsec/1e9
  if int(f[2],16)&1:
   clock=time.CLOCK_MONOTONIC if int(f[1],16)==1 else time.CLOCK_REALTIME
   return t-time.clock_gettime(clock)
  return t
 except Exception:
  return 0

def children(pid):
 p=subprocess.run(["ps","--ppid",str(pid),"-o","pid="],capture_output=True,text=True)
 return p.stdout.strip()

def v5_recorded():
 with open(W/"clean/learning_curve.csv") as f:
  return any(r["batch"]=="v5" for r in csv.DictReader(f))

if len(sys.argv)>1 and sys.argv[1]=="--check":
 print("alive",alive(PID),"sleep",remaining_sleep(PID),"children",children(PID),"v5",v5_recorded())
 sys.exit(0)

deadline=time.time()+8*3600
while time.time()<deadline:
 current=int((W/"clean/lc_driver.pid").read_text().strip())
 if current!=PID or not alive(PID):
  print("original driver exited; new driver loads the fixed code",flush=True)
  if v5_recorded():
   subprocess.run([sys.executable,"-u",str(W/"scripts/learning_curve_git_sync.py"),"v5"])
  break
 if v5_recorded() and not children(PID) and 90<remaining_sleep(PID)<=300:
  # The old driver has finished its final loop actions and is in its five-minute idle sleep.
  time.sleep(2)
  if children(PID) or remaining_sleep(PID)<80:
   continue
  print("v5 finished; publishing with fixed sync",flush=True)
  rc=subprocess.run([sys.executable,"-u",str(W/"scripts/learning_curve_git_sync.py"),"v5"]).returncode
  print("sync exit",rc,flush=True)
  if alive(PID) and not children(PID) and remaining_sleep(PID)>30:
   print("restarting idle driver to load fixed sync",flush=True)
   os.kill(PID,signal.SIGTERM)
  break
 time.sleep(10)
