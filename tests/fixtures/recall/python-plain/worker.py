import time

from service import register

while True:
    register("tick")
    time.sleep(1)
