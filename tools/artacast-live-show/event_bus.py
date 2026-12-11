#!/usr/bin/env python3
"""
Non-blocking local TCP JSON-Lines Pub/Sub bus (127.0.0.1:8765).
- Carries control/transcript/clock/Q&A events only (NO raw audio).
- Each subscriber has a bounded queue (maxsize=128) and dedicated writer task.
- Slow subscribers drop their oldest queued message instead of blocking peers.
"""
import asyncio
import contextlib

SUBSCRIBERS: dict[asyncio.StreamWriter, asyncio.Queue[bytes]] = {}
MAX_QUEUE_SIZE = 128

async def _writer_loop(writer: asyncio.StreamWriter, q: asyncio.Queue[bytes]):
    try:
        while True:
            line = await q.get()
            writer.write(line)
            await writer.drain()
    except (ConnectionResetError, BrokenPipeError, asyncio.CancelledError):
        pass
    finally:
        SUBSCRIBERS.pop(writer, None)
        with contextlib.suppress(Exception):
            writer.close()
            await writer.wait_closed()

async def handle_client(reader: asyncio.StreamReader, writer: asyncio.StreamWriter):
    q: asyncio.Queue[bytes] = asyncio.Queue(maxsize=MAX_QUEUE_SIZE)
    SUBSCRIBERS[writer] = q
    writer_task = asyncio.create_task(_writer_loop(writer, q))
    try:
        while line := await reader.readline():
            for peer, peer_q in list(SUBSCRIBERS.items()):
                if peer is writer:
                    continue
                if peer_q.full():
                    with contextlib.suppress(asyncio.QueueEmpty):
                        peer_q.get_nowait()  # Drop oldest for slow consumer
                with contextlib.suppress(asyncio.QueueFull):
                    peer_q.put_nowait(line)
    except (ConnectionResetError, asyncio.CancelledError):
        pass
    finally:
        SUBSCRIBERS.pop(writer, None)
        writer_task.cancel()
        with contextlib.suppress(asyncio.CancelledError):
            await writer_task

async def main():
    server = await asyncio.start_server(handle_client, "127.0.0.1", 8765)
    print("[EventBus] Listening on 127.0.0.1:8765 (per-subscriber drop-oldest queues)")
    async with server:
        await server.serve_forever()

if __name__ == "__main__":
    asyncio.run(main())
