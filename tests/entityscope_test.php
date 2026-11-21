<?php

require __DIR__ . '/bootstrap.php';
load_src('EntityScope');

use GlpiPlugin\Mist\EntityScope;

// Suite rule 9: linkable = in the row's entity, or in an ancestor entity AND recursive.
check('asset in the same entity is linkable', EntityScope::assetLinkable(5, 5, false, [1, 2]));
check('recursive asset in an ancestor is linkable', EntityScope::assetLinkable(5, 2, true, [1, 2]));
check('non-recursive asset in an ancestor is NOT linkable', !EntityScope::assetLinkable(5, 2, false, [1, 2]));
check('asset in an unrelated entity is NOT linkable, recursive or not', !EntityScope::assetLinkable(5, 9, true, [1, 2]));
check('recursive asset in a descendant is NOT linkable (visibility flows down only)', !EntityScope::assetLinkable(2, 5, true, [1]));

check('mapped usable site gives the site entity', EntityScope::stamp(4, true, 1) === 4);
check('unmapped site gives the connection entity, never root', EntityScope::stamp(0, false, 1) === 1);
check('site with entity but not usable (missing/out of scope) gives the connection entity', EntityScope::stamp(4, false, 1) === 1);
check('a usable site mapped to ROOT stamps root, not the connection entity', EntityScope::stamp(0, true, 5) === 0);
check('connection owned by root stamps root', EntityScope::stamp(0, false, 0) === 0);
check('in scope', EntityScope::inScope(3, [1, 2, 3]));
check('not in scope', !EntityScope::inScope(9, [1, 2, 3]));
check('empty scope contains nothing', !EntityScope::inScope(1, []));

done();
