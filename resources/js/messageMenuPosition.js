// Fixed-position portal: clamp the actual measured menu to the visible viewport.
export function menuPosition(anchor, panel, viewport, preferredBounds, mine=false) {
  const gap=8, margin=8;
  const leftEdge=viewport.left+margin, rightEdge=viewport.right-margin;
  const topEdge=viewport.top+margin, bottomEdge=viewport.bottom-margin;
  let left=leftEdge, right=rightEdge;
  if(preferredBounds && Math.min(rightEdge,preferredBounds.right-4)-Math.max(leftEdge,preferredBounds.left+4)>=panel.width){
    left=Math.max(leftEdge,preferredBounds.left+4);right=Math.min(rightEdge,preferredBounds.right-4);
  }
  const x=mine?anchor.right-panel.width:anchor.left;
  const above=anchor.top-gap-panel.height,below=anchor.bottom+gap;
  const y=below+panel.height<=bottomEdge||below-topEdge<bottomEdge-anchor.top?below:above;
  return {left:Math.max(left,Math.min(x,right-panel.width)),top:Math.max(topEdge,Math.min(y,bottomEdge-panel.height))};
}
