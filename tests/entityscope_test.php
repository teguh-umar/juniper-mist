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

done();
