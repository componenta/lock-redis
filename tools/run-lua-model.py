#!/usr/bin/env python3
"""Run the diagnostic under the system Lua 5.4 library (no Redis server)."""
import ctypes as c
import ctypes.util
import os
from pathlib import Path

os.chdir(Path(__file__).resolve().parents[1])
libname = ctypes.util.find_library('lua5.4')
if not libname:
    raise SystemExit('Lua 5.4 shared library is required.')
lua = c.CDLL(libname)
lua.luaL_newstate.restype = c.c_void_p
lua.luaL_openlibs.argtypes = [c.c_void_p]
lua.luaL_loadfilex.argtypes = [c.c_void_p, c.c_char_p, c.c_char_p]
lua.lua_pcallk.argtypes = [c.c_void_p, c.c_int, c.c_int, c.c_int, c.c_longlong, c.c_void_p]
lua.lua_tolstring.argtypes = [c.c_void_p, c.c_int, c.c_void_p]
lua.lua_tolstring.restype = c.c_char_p
lua.lua_close.argtypes = [c.c_void_p]
state = lua.luaL_newstate()
if not state:
    raise SystemExit('Cannot allocate Lua state.')
try:
    lua.luaL_openlibs(state)
    result = lua.luaL_loadfilex(state, b'tests/lua-model.lua', None)
    if result == 0:
        result = lua.lua_pcallk(state, 0, 0, 0, 0, None)
    if result:
        raise SystemExit(lua.lua_tolstring(state, -1, None).decode('utf-8', 'replace'))
finally:
    lua.lua_close(state)
