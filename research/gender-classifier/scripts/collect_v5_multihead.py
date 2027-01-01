#!/usr/bin/env python3
"""Collect the replacement v5 joint run and add its results to the learning curve."""
import os,sys,time,json,subprocess
sys.path.insert(0,"/workspace/gender_fb/scripts")
import learning_curve_driver as d
import finish_lc_sync_v5 as idle

ref="artafather/fb-gender-lc-multihead"
name="fb-gender-lc-multihead"
out=os.path.join(d.KAGGLE,"out_v5_"+name)

def collect():
 time.sleep(90)
 deadline=time.time()+6*3600
 while time.time()<deadline:
  p=d.kaggle_cmd("artafather",["kernels","status",ref])
  s=p.stdout+p.stderr
  if "KernelWorkerStatus.COMPLETE" in s:
   os.makedirs(out,exist_ok=True)
   p=d.kaggle_cmd("artafather",["kernels","output",ref,"-p",out])
   print("downloaded",p.returncode,flush=True)
   break
  if any(x in s for x in ["KernelWorkerStatus.ERROR","KernelWorkerStatus.CANCEL"]):
   os.makedirs(out,exist_ok=True)
   d.kaggle_cmd("artafather",["kernels","output",ref,"-p",out])
   print("replacement run failed",flush=True)
   return 1
  time.sleep(60)
 else:
  print("timed out",flush=True);return 1

 if not os.path.exists(os.path.join(out,"metrics_multihead.json")):
  print("missing metrics",flush=True);return 1

 while time.time()<deadline:
  pid=int(open(os.path.join(d.CLEAN,"lc_driver.pid")).read().strip())
  if idle.v5_recorded() and not idle.children(pid) and 90<idle.remaining_sleep(pid)<=300:
   curve=d.pd.read_csv(d.LC_CSV)
   exists=((curve.batch.astype(str)=="v5") & curve.model.astype(str).str.startswith("multihead_")).any()
   if exists:
    print("v5 joint results already recorded",flush=True);return 0
   # Evaluate the same output format used by the driver.
   d.evaluate_and_append("v5",{name:out})
   d.check_plateau()
   d.commit_and_push("v5")
   print("v5 joint results recorded and synced",flush=True)
   return 0
  time.sleep(10)
 print("downloaded results, but driver was not idle for recording",flush=True)
 return 1

if __name__=="__main__":
 sys.exit(collect())
